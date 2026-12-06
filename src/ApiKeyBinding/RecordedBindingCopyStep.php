<?php

declare(strict_types=1);

namespace Thallo\Tenancy\ApiKeyBinding;

use Thallo\Tenancy\Enablement\EnablementStep;
use Thallo\Tenancy\Enablement\EnablementStore;
use Thallo\Tenancy\System\SystemFlags;

/**
 * Provision's API-key step: on a site whose workspaces are on, copy each binding Thallo recorded
 * (before keys carried their own) onto its key ({@see ApiKeyBindingTransition::copyRecorded()}).
 * Until a key is copied it is refused, so an upgraded site never serves an old bound key as
 * unbound. Restartable; a site with workspaces off, or part-way through turning them on, keeps
 * its records for adoption.
 */
final class RecordedBindingCopyStep
{
    public function __construct(
        private readonly ApiKeyBindingTransition $transition,
        private readonly SystemFlags $flags,
        private readonly EnablementStore $enablement,
    ) {
    }

    /**
     * @return array{skipped: ?string, copied: int, dropped: int, kept: array<string, string>}
     */
    public function run(): array
    {
        if (!$this->flags->tenancyEnabled() || $this->enablement->step() !== EnablementStep::ON) {
            return ['skipped' => 'workspaces are off', 'copied' => 0, 'dropped' => 0, 'kept' => []];
        }
        $result = $this->transition->copyRecorded();

        return [
            'skipped' => null,
            'copied' => count($result['copied']),
            'dropped' => count($result['dropped']),
            'kept' => $result['kept'],
        ];
    }
}
