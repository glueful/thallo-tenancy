<?php

declare(strict_types=1);

namespace Thallo\Tenancy\ApiKeyBinding;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Thallo\Tenancy\Adoption\AdoptionContributor;

/**
 * API keys' part in turning workspaces on: the keys recorded for the single store
 * ({@see PendingApiKeyBindings}) are bound to the default workspace inside the flip, and nothing
 * else is. A recorded key that can't be bound (already bound elsewhere) keeps its record and is
 * refused until someone deals with it; the enablement goes on, and the skip is logged.
 *
 * Between this flip and enforcement starting, a bound key is refused at login, as it is during
 * every other part of the turn-on.
 */
final class ApiKeyAdoptionContributor implements AdoptionContributor
{
    public const ID = 'thallo.api_keys';

    public function __construct(private readonly ApiKeyBindingTransition $transition)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    /** `api_keys` is not a workspace table: its binding is a column the framework owns. */
    public function tables(): array
    {
        return [];
    }

    public function adopt(ApplicationContext $context, string $tenantUuid): void
    {
        $result = $this->transition->adopt($tenantUuid);
        if ($result['skipped'] !== []) {
            FrameworkLogger::for($context)->warning('API keys recorded for the single store were not bound', [
                'skipped' => $result['skipped'],
            ]);
        }
    }
}
