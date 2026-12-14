<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Enablement;

use Glueful\Database\Connection;
use Thallo\Tenancy\Adoption\LateAdoption;
use Thallo\Tenancy\Contracts\StarterCoverageCheck;
use Thallo\Tenancy\Contracts\StaticWriteAudit;
use Thallo\Tenancy\Resolution\ResolutionActivationStep;
use Thallo\Tenancy\Resolution\ResolutionActivationStore;
use Thallo\Tenancy\Retrofit\RetrofitDiagnostics;
use Thallo\Tenancy\System\SystemFlags;
use Thallo\Contracts\Tenancy\RolePolicyDiagnostics;
use Thallo\Contracts\Tenancy\SignupDiagnostics;

/** Read-only operational diagnosis for the tenancy schema, state tuple, provenance, and write audit. */
final class TenancyDiagnostics
{
    public function __construct(
        private readonly RetrofitDiagnostics $retrofit,
        private readonly SystemFlags $flags,
        private readonly EnablementStore $enablement,
        private readonly ResolutionActivationStore $resolution,
        private readonly Connection $connection,
        private readonly StaticWriteAudit $writeAudit,
        private readonly ?StarterCoverageCheck $coverage = null,
        private readonly ?RolePolicyDiagnostics $rolePolicy = null,
        private readonly ?SignupDiagnostics $signup = null,
        private readonly ?LateAdoption $adoption = null,
    ) {
    }

    /** @return array{sections:array<string,array{status:string,detail:mixed}>,ok:bool} */
    public function report(): array
    {
        $tables = $this->retrofit->checkTables();
        $agreement = $this->retrofit->checkAgreement();
        $tablesCoherent = true;
        foreach ($tables as $table) {
            $tablesCoherent = $tablesCoherent && $table['ok'];
        }
        $sections = [
            'schema' => $this->section(
                $agreement['ok'] && (
                    $this->flags->schemaState() === 'none'
                    || $tablesCoherent
                ),
                ['tables' => $tables, 'agreement' => $agreement],
            ),
            'state' => $this->stateSection(),
            'enforcement' => $this->enforcementSection(),
            'provenance' => $this->provenanceSection(),
            'collections' => $this->collectionsSection(),
            'without_workspace' => $this->withoutWorkspaceSection(),
            'domain_reverification' => $this->domainReverificationSection(),
            'static_write_audit' => $this->auditSection(),
            'role_policy' => $this->rolePolicySection(),
            'cost_permissions' => self::costPermissionsSection($this->rolePolicy?->costCapabilityGaps() ?? []),
            'public_signup' => $this->signupSection(),
        ];

        $ok = true;
        foreach ($sections as $section) {
            $ok = $ok && $section['status'] !== 'fail';
        }

        return [
            'sections' => $sections,
            'ok' => $ok,
        ];
    }

    /** @return array{status:string,detail:mixed} */
    private function stateSection(): array
    {
        $step = $this->enablement->step();
        $enabled = $this->flags->tenancyEnabled();
        $barrier = $this->flags->get('tenancy.retrofit_active') === '1';
        $valid = match ($step) {
            EnablementStep::OFF => !$enabled && $this->flags->schemaState() === 'none',
            EnablementStep::ON => $enabled && !$barrier,
            EnablementStep::DISABLING => $enabled,
            EnablementStep::DISABLED_WIDENED => !$enabled,
            EnablementStep::RELOADING, EnablementStep::FINALIZING => $enabled && $barrier,
            EnablementStep::FAILED => true,
            default => !$enabled || $barrier,
        };
        $resolution = $this->resolution->step();
        $valid = $valid && ($resolution !== ResolutionActivationStep::FULL || $enabled);
        $transitional = in_array(
            $step,
            [EnablementStep::DISABLING, EnablementStep::RELOADING, EnablementStep::FINALIZING],
            true,
        ) || ($step === EnablementStep::DISABLED_WIDENED && $barrier);

        return [
            'status' => $valid ? ($transitional ? 'warn' : 'ok') : 'fail',
            'detail' => [
                'step' => $step->value,
                'enabled' => $enabled,
                'barrier' => $barrier,
                'resolution' => $resolution->value,
            ],
        ];
    }

    /** @return array{status:string,detail:mixed} */
    private function enforcementSection(): array
    {
        if ($this->flags->tenancyEnabled()) {
            return ['status' => 'ok', 'detail' => 'Tenant enforcement is enabled.'];
        }
        if ($this->enablement->step() !== EnablementStep::DISABLED_WIDENED) {
            return ['status' => 'info', 'detail' => 'Tenancy has not been enabled.'];
        }

        $tenantUuid = $this->flags->defaultTenantUuid();
        $payload = Connection::applyInsertHooks('content_types', ['title' => 'diagnostic']);
        $hook = $tenantUuid !== null && ($payload['tenant_uuid'] ?? null) === $tenantUuid;
        $read = $this->connection->table('content_types')->limit(1)->first();
        return $this->section($hook, ['compat_hook' => $hook, 'unscoped_read' => $read !== null]);
    }

    /** @return array{status:string,detail:mixed} */
    private function provenanceSection(): array
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('starter_provenance')) {
            return ['status' => 'info', 'detail' => 'Starter provenance table is not installed.'];
        }
        if ($this->coverage === null) {
            return ['status' => 'info', 'detail' => 'Starter coverage checker unavailable.'];
        }
        $violations = $this->coverage->coverageViolations();
        return ['status' => $violations === [] ? 'ok' : 'warn', 'detail' => $violations];
    }

    /**
     * Commerce or payments data that belongs to no workspace, so that nobody sees it. A warning: the
     * site works without it.
     *
     * @return array{status:string,detail:mixed}
     */
    private function withoutWorkspaceSection(): array
    {
        $unfinished = $this->adoption?->unfinished() ?? [];

        return ['status' => $unfinished === [] ? 'ok' : 'warn', 'detail' => $unfinished];
    }

    /** @return array{status:string,detail:mixed} */
    private function collectionsSection(): array
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('collection_definitions')) {
            return ['status' => 'ok', 'detail' => 'Collections pack is absent.'];
        }
        $count = $this->connection->table('collection_definitions')->count();
        return [
            'status' => $count === 0 ? 'ok' : ($this->flags->tenancyEnabled() ? 'warn' : 'info'),
            'detail' => ['definitions' => $count, 'tenant_support' => 'deferred'],
        ];
    }

    /** @return array{status:string,detail:mixed} */
    private function auditSection(): array
    {
        $audit = $this->writeAudit->run();
        if (!$audit['available']) {
            return ['status' => 'info', 'detail' => 'Static audit unavailable in this deployment.'];
        }
        $ok = $audit['unclassified'] === []
            && $audit['bucketViolations'] === []
            && $audit['wrapperMismatches'] === [];
        return $this->section($ok, $audit);
    }

    /** @return array{status:string,detail:mixed} */
    private function domainReverificationSection(): array
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('tenant_domains')) {
            return ['status' => 'info', 'detail' => 'Tenant domains table is not installed.'];
        }
        $statement = $this->connection->getPDO()->query(
            "SELECT uuid FROM tenant_domains WHERE verification_status NOT IN "
            . "('pending','verified','revoked') OR (last_check_status IS NOT NULL "
            . "AND last_check_status NOT IN ('verified','dns_error','mismatch')) "
            . 'OR consecutive_failures < 0 ORDER BY uuid'
        );
        $domains = array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));

        return $this->section($domains === [], ['incoherent_domain_uuids' => $domains]);
    }

    /** @return array{status:string,detail:mixed} */
    private function section(bool $ok, mixed $detail): array
    {
        return ['status' => $ok ? 'ok' : 'fail', 'detail' => $detail];
    }

    /** @return array{status:string,detail:mixed} */
    private function rolePolicySection(): array
    {
        if ($this->rolePolicy === null) {
            return ['status' => 'info', 'detail' => 'Role policy diagnostics unavailable.'];
        }
        $rows = $this->rolePolicy->driftRows();
        return ['status' => $rows === [] ? 'ok' : 'warn', 'detail' => $rows];
    }

    /**
     * Workspace roles that can manage commerce but can't see costs. `info`, never `warn`: the
     * operator may have withheld costs on purpose, so this names the roles and changes nothing.
     *
     * @param list<string> $roles
     * @return array{status:string,detail:mixed}
     */
    public static function costPermissionsSection(array $roles): array
    {
        if ($roles === []) {
            return ['status' => 'ok', 'detail' => []];
        }

        return ['status' => 'info', 'detail' => [
            'roles' => $roles,
            'message' => 'Workspace roles ' . implode(', ', $roles) . " can manage commerce but can't see "
                . 'costs. If they should, add commerce.costs.view (and commerce.costs.edit) to them in '
                . 'config/tenancy.php.',
        ]];
    }

    /** @return array{status:string,detail:mixed} */
    private function signupSection(): array
    {
        return $this->signup?->check()
            ?? ['status' => 'info', 'detail' => 'Public signup diagnostics unavailable.'];
    }
}
