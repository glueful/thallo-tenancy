<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Purge\Handlers;

use Glueful\Bootstrap\ApplicationContext;
use Thallo\Tenancy\ApiKeyBinding\ApiKeyBindingTransition;
use Thallo\Tenancy\Purge\PurgeHandler;

/**
 * Deleting a workspace revokes its API keys. The workspace stopped being active when the purge was
 * requested, so from then on its keys were already refused on every request and no new key could
 * be bound to it; revoking makes that permanent, and verify() fails while any live key is left
 * (one rotated during the purge, say), so the purge is retried until none is.
 */
final class ApiKeysPurgeHandler implements PurgeHandler
{
    public function __construct(private readonly ApiKeyBindingTransition $transition)
    {
    }

    public function id(): string
    {
        return 'thallo.api_keys';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function prepare(ApplicationContext $context, string $tenantUuid): array
    {
        return [];
    }

    public function purge(ApplicationContext $context, string $tenantUuid, array $artifacts): void
    {
        $this->transition->revokeFor($tenantUuid);
    }

    public function verify(ApplicationContext $context, string $tenantUuid, array $artifacts): bool
    {
        return $this->transition->noneLeftFor($tenantUuid);
    }
}
