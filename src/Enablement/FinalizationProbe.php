<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Enablement;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Extensions\Contracts\Tenancy\TenantEnforcementProbe;
use Glueful\Extensions\Contracts\Tenancy\TenantRuntimeReadiness;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobCreatedHook;
use Thallo\Tenancy\Adoption\AdoptionContributorRegistry;
use Thallo\Tenancy\Cache\TenantCacheSegment;
use Thallo\Tenancy\System\SystemFlags;
use Thallo\Tenancy\ThalloTenantTables;

/** Proves that a fresh process enforces every SP1 boundary before it may report ON. */
final class FinalizationProbe
{
    private const CONTRACT_RESOLVER = 'Glueful\\Extensions\\Contracts\\Tenancy\\CurrentTenantResolver';
    private const CONTRACT_RUNNER = 'Glueful\\Extensions\\Contracts\\Tenancy\\TenantContextRunner';

    public function __construct(
        private readonly SystemFlags $flags,
        private readonly Connection $db,
        private readonly TenantRuntimeReadiness $readiness,
        private readonly TenantCacheSegment $segment,
        private readonly ?TenantContextRunner $runner = null,
        private readonly ?TenantEnforcementProbe $enforcementProbe = null,
        private readonly ?BlobCreatedHook $blobCreatedHook = null,
        private readonly ?BlobAccessPolicy $blobAccessPolicy = null,
        private readonly ?AdoptionContributorRegistry $adoptionRegistry = null,
    ) {
    }

    public function passes(ApplicationContext $context): bool
    {
        return $this->report($context)['ok'];
    }

    /**
     * @return array{bindings:bool,blobPolicy:bool,enabled:bool,ready:bool,enforcement:bool,
     *     scopedQuery:bool,segment:bool,ok:bool,unregistered:list<string>,error:?string}
     */
    public function report(ApplicationContext $context): array
    {
        $container = $context->getContainer();
        $bindings = $container->has(self::CONTRACT_RESOLVER) && $container->has(self::CONTRACT_RUNNER);
        $blobPolicy = $this->blobCreatedHook !== null
            && $this->blobAccessPolicy !== null
            && $this->blobCreatedHook === $this->blobAccessPolicy;
        $enabled = $this->flags->tenancyEnabled();
        $ready = $this->readiness->isReady($context);
        $defaultTenant = $this->flags->defaultTenantUuid() ?? '';

        $unregistered = $this->unregisteredTables();
        $enforcement = $this->enforcementProbe !== null && $unregistered === [];
        $error = null;
        $scopedQuery = false;
        $hasSegment = false;

        if (
            $bindings
            && $blobPolicy
            && $enabled
            && $ready
            && $enforcement
            && $defaultTenant !== ''
            && $this->runner !== null
        ) {
            try {
                $this->runner->runAsTenant(
                    $defaultTenant,
                    function () use (&$scopedQuery, &$hasSegment, $context): void {
                        $this->db->table('content_types')->select(['id'])->limit(1)->get();
                        $scopedQuery = true;
                        $hasSegment = str_starts_with($this->segment->segment($context, 'render'), 'tenant:');
                    },
                );
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
                $scopedQuery = false;
                $hasSegment = false;
            }
        }

        $ok = $bindings
            && $blobPolicy
            && $enabled
            && $ready
            && $enforcement
            && $scopedQuery
            && $hasSegment;

        return [
            'bindings' => $bindings,
            'blobPolicy' => $blobPolicy,
            'enabled' => $enabled,
            'ready' => $ready,
            'enforcement' => $enforcement,
            'scopedQuery' => $scopedQuery,
            'segment' => $hasSegment,
            'ok' => $ok,
            'unregistered' => $unregistered,
            'error' => $error,
        ];
    }

    /**
     * What still keeps workspaces from being on, in this process: empty when {@see passes()}. A check
     * that only fails because an earlier one did is not repeated.
     *
     * @return list<array{code: string, message: string}>
     */
    public function waitingFor(ApplicationContext $context): array
    {
        $report = $this->report($context);
        if ($report['ok']) {
            return [];
        }
        if (!$report['bindings'] || $this->runner === null || $this->enforcementProbe === null) {
            return [[
                'code' => 'extension',
                'message' => 'The workspaces extension (glueful/tenancy) is not loaded yet. Restart PHP and the '
                    . 'queue workers and continue. If this stays, run php glueful extensions:cache, restart '
                    . 'again and continue.',
            ]];
        }

        $waiting = [];
        if (!$report['blobPolicy']) {
            $waiting[] = [
                'code' => 'files',
                'message' => "The rule that keeps each workspace's uploaded files apart is not in use: an extension "
                    . 'or code of your own has put another in its place. Switch that off and continue.',
            ];
        }
        if (!$report['enabled']) {
            $waiting[] = [
                'code' => 'flag',
                'message' => 'Workspaces are not recorded as on in the database (tenancy.enabled in '
                    . 'thallo_system_flags), though this site was about to finish. Set it back to 1 and continue.',
            ];
        } elseif (!$report['ready']) {
            $waiting[] = [
                'code' => 'workspace',
                'message' => 'The first workspace must exist, be active and be the only active one until workspaces '
                    . 'are on. See them with php glueful thallo:tenancy:tenant list.',
            ];
        }
        if ($report['unregistered'] !== []) {
            $waiting[] = [
                'code' => 'tables',
                'message' => 'These tables are not kept apart by workspace yet: '
                    . implode(', ', $report['unregistered']) . '. Run php glueful extensions:cache, restart PHP and '
                    . 'the queue workers, and continue. If this stays, update the extension that owns them.',
            ];
        }
        if ($waiting === []) {
            $waiting[] = [
                'code' => 'content',
                'message' => 'Reading the content of the first workspace did not work'
                    . ($report['error'] === null ? '.' : ': ' . $report['error'])
                    . ' Fix the cause and continue.',
            ];
        }

        return $waiting;
    }

    /**
     * Tables that hold a workspace's data and are not under enforcement in this process.
     *
     * @return list<string>
     */
    private function unregisteredTables(): array
    {
        $tables = ThalloTenantTables::tableNames();
        foreach ($this->adoptionRegistry?->all() ?? [] as $contributor) {
            $tables = [...$tables, ...$contributor->tables()];
        }

        return array_values(array_unique(array_filter(
            $tables,
            fn (string $table): bool => $this->enforcementProbe?->isRegistered($table) !== true,
        )));
    }
}
