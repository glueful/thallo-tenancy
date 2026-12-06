<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Http\Middleware;

use Glueful\Bindings\BindingRegistry;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Http\Response;
use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Tenancy\Tenant\SingleStoreTenant;

/**
 * The public collections API's workspace rule, after `optional_api_key` has authenticated the key.
 *
 * - Anonymous requests can't choose a workspace (`X-Tenant-Id`).
 * - With workspaces enforced, a key must be bound to a workspace: the framework binding of the key
 *   that authenticated this request (`api_key_binding`, type `tenant`). A workspace found from the
 *   host is not enough, since an unbound key can arrive on any workspace's host. The framework has
 *   already pinned the request to the key's workspace and refused a conflicting host or header;
 *   this checks the pin agrees, as a second line.
 * - With workspaces off there is one store, so any valid key is in it; a header naming another
 *   workspace is refused.
 */
final class CollectionsTenantBindingMiddleware implements RouteMiddleware
{
    private const TYPE = 'tenant';

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SingleStoreTenant $singleStore,
        private readonly ?CurrentTenantResolver $current = null,
        private readonly ?TenantContextRunner $runner = null,
    ) {
    }

    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        $keyUuid = trim((string) $request->attributes->get('api_key_uuid', ''));
        $headerTenant = trim((string) $request->headers->get('X-Tenant-Id', ''));
        if ($keyUuid === '') {
            return $headerTenant === ''
                ? $next($request)
                : Response::forbidden('Anonymous collection requests cannot select a tenant explicitly.');
        }

        if ($this->workspacesEnforced()) {
            $binding = $request->attributes->get('api_key_binding');
            $boundTenant = is_array($binding) && ($binding['type'] ?? null) === self::TYPE
                ? trim((string) ($binding['id'] ?? ''))
                : '';
            if ($boundTenant === '') {
                return Response::forbidden('This API key is not bound to a workspace.');
            }
            $resolvedTenant = $this->current?->tenantUuid($this->context) ?? '';
            if (
                ($headerTenant !== '' && $headerTenant !== $boundTenant)
                || ($resolvedTenant !== '' && $resolvedTenant !== $boundTenant)
            ) {
                return Response::forbidden('The API key workspace binding conflicts with the selected workspace.');
            }

            return $next($request);
        }

        $store = $this->singleStore->defaultUuidOrNull() ?? '';
        if ($headerTenant !== '' && $headerTenant !== $store) {
            return Response::forbidden('The API key workspace binding conflicts with the selected workspace.');
        }

        return $this->runner !== null && $store !== ''
            ? $this->runner->runAsTenant($store, static fn () => $next($request))
            : $next($request);
    }

    private function workspacesEnforced(): bool
    {
        try {
            return BindingRegistry::fromContext($this->context)->enforcing($this->context, self::TYPE);
        } catch (\Throwable) {
            return false;
        }
    }
}
