<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Enablement;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Extensions\Contracts\Tenancy\TenantRuntimeReadiness;
use Glueful\Extensions\Contracts\Tenancy\TenantProvisioner;
use Thallo\Tenancy\Adoption\AdoptionContributorRegistry;
use Thallo\Tenancy\ApiKeyBinding\ApiKeyBindingTransition;
use Thallo\Tenancy\Cache\CacheTransition;
use Thallo\Tenancy\Retrofit\RetrofitMaintenanceGuard;
use Thallo\Tenancy\Retrofit\SchemaRetrofit;
use Thallo\Tenancy\System\SystemFlags;

/** Resumable SP1 enablement state machine. */
final class TenancyEnablement
{
    private const FINISH = 'Run php glueful thallo:tenancy:enable to finish; it says what is missing, if anything '
        . 'is. If you do not want workspaces, run php glueful thallo:tenancy:disable after that.';
    private const RETRY = 'Fix the cause, then run php glueful thallo:tenancy:enable --retry. If you do not want '
        . 'workspaces, finish first, then run php glueful thallo:tenancy:disable.';

    /** Set once this process has switched enforcement on. */
    private bool $activatedHere = false;

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly EnablementStore $store,
        private readonly EnablementLock $lock,
        private readonly SystemFlags $flags,
        private readonly ExtensionActivationContract $activation,
        private readonly FinalizationProbe $finalizationProbe,
        private readonly TenantRuntimeReadiness $readiness,
        private readonly RetrofitMaintenanceGuard $guard,
        private readonly CacheTransition $cacheTransition,
        private readonly Connection $connection,
        private readonly ?DisableGates $disableGates = null,
        private readonly ?DisableProbe $disableProbe = null,
        private readonly ?CacheStore $cache = null,
        private readonly ?AdoptionContributorRegistry $adoptionRegistry = null,
        private readonly ?ApiKeyBindingTransition $apiKeyBindings = null,
    ) {
    }

    public function status(): EnablementStatus
    {
        $step = $this->store->step();
        $cliFallback = $step === EnablementStep::AWAITING_INSTALL
            ? 'composer require ' . ExtensionActivation::PACKAGE . '   # then: php glueful tenancy:enable'
            : null;

        return new EnablementStatus(
            step: $step,
            enabled: $this->flags->tenancyEnabled(),
            schemaState: $this->flags->schemaState(),
            progress: $step->progress(),
            reloading: $step === EnablementStep::RELOADING
                || $step === EnablementStep::FINALIZING
                || ($step === EnablementStep::DISABLED_WIDENED && $this->guardPersistedActive()),
            mode: $this->readiness->mode($this->context),
            pendingSlug: $this->store->pendingSlug(),
            pendingName: $this->store->pendingName(),
            failure: $this->store->failure(),
            cliFallback: $cliFallback,
            blockers: in_array($step, self::PRE_RETROFIT, true) ? $this->blockers() : [],
            waitingFor: $this->waitingFor($step),
        );
    }

    /**
     * What keeps the last step from finishing. The process that switched enforcement on booted without
     * the extension, so it always waits for the next one and has nothing to report.
     *
     * @return list<array{code: string, message: string}>
     */
    private function waitingFor(EnablementStep $step): array
    {
        return !$this->activatedHere && in_array($step, [EnablementStep::RELOADING, EnablementStep::FINALIZING], true)
            ? $this->finalizationProbe->waitingFor($this->context)
            : [];
    }

    /** The steps before the retrofit, while a blocker can still stop the flow. */
    private const PRE_RETROFIT = [
        EnablementStep::OFF,
        EnablementStep::INSTALLING,
        EnablementStep::AWAITING_INSTALL,
        EnablementStep::ENABLING_EXTENSION,
        EnablementStep::AWAITING_PROVIDER_BOOT,
        EnablementStep::MIGRATING_EXTENSION,
        EnablementStep::AWAITING_CONFIRM,
    ];

    /**
     * What would refuse enabling, said before anything starts: the flow refuses on the same two
     * conditions, and used to find the collections one only after installing the extension.
     *
     * @return list<array{code: string, message: string}>
     */
    private function blockers(): array
    {
        $blockers = [];
        if ($this->hasCollections()) {
            $blockers[] = [
                'code' => 'collections',
                'message' => 'A data collection is defined, and collections cannot be split into workspaces yet. '
                    . 'Delete the collections to enable workspaces.',
            ];
        }
        if (!$this->cacheTransition->supportsPatternPurge()) {
            $blockers[] = [
                'code' => 'cache',
                'message' => 'The cache driver cannot delete keys by pattern, which workspaces need. '
                    . 'Use Redis (CACHE_DRIVER=redis).',
            ];
        }
        return $blockers;
    }

    public function begin(): EnablementStatus
    {
        return $this->lock->withLock(function (): EnablementStatus {
            $step = $this->store->step();

            if ($step === EnablementStep::DISABLED_WIDENED) {
                if (!$this->disabledPairSettled()) {
                    throw new EnablementException('Disabled-widened mode is awaiting fresh-boot verification.');
                }

                $this->guard->begin();
                try {
                    $this->cacheTransition->purge();
                    if (
                        !$this->store->compareAndSet(
                            EnablementStep::DISABLED_WIDENED,
                            EnablementStep::ENABLING_ENFORCEMENT,
                        )
                    ) {
                        throw new EnablementException('Re-enable transition lost a CAS race.');
                    }
                } catch (\Throwable $exception) {
                    $this->store->recordFailure(EnablementStep::DISABLED_WIDENED, $exception->getMessage());
                    return $this->status();
                }

                return $this->activateEnforcement();
            }

            if ($step === EnablementStep::ENABLING_ENFORCEMENT) {
                return $this->activateEnforcement();
            }

            if (($step === EnablementStep::OFF || $step === EnablementStep::INSTALLING) && $this->hasCollections()) {
                $this->store->recordFailure(
                    EnablementStep::OFF,
                    'Enable blocked: a data collection is defined, and collections cannot be split into '
                    . 'workspaces yet.',
                );
                return $this->status();
            }

            if (
                ($step === EnablementStep::OFF || $step === EnablementStep::INSTALLING)
                && !$this->cacheTransition->supportsPatternPurge()
            ) {
                $this->store->recordFailure(
                    EnablementStep::OFF,
                    'Tenancy requires a cache driver that supports pattern purge.',
                );
                return $this->status();
            }

            if (
                in_array($step, [
                EnablementStep::OFF,
                EnablementStep::INSTALLING,
                EnablementStep::AWAITING_INSTALL,
                EnablementStep::ENABLING_EXTENSION,
                EnablementStep::AWAITING_PROVIDER_BOOT,
                ], true)
            ) {
                $this->store->setStep(EnablementStep::MIGRATING_EXTENSION);
                return $this->status();
            }

            if ($step === EnablementStep::MIGRATING_EXTENSION) {
                $migration = $this->activation->migrate();
                if ($migration['failed'] !== []) {
                    $this->store->recordFailure(
                        EnablementStep::MIGRATING_EXTENSION,
                        'Extension migration failed: ' . implode(', ', $migration['failed']),
                    );
                    return $this->status();
                }

                $this->store->setStep(EnablementStep::AWAITING_CONFIRM);
                return $this->status();
            }

            return $this->status();
        });
    }

    public function confirm(string $slug, string $name, string $ownerUserUuid): EnablementStatus
    {
        return $this->lock->withLock(function () use ($slug, $name, $ownerUserUuid): EnablementStatus {
            $step = $this->store->step();
            if ($step !== EnablementStep::AWAITING_CONFIRM && $step !== EnablementStep::RETROFITTING) {
                throw new StaleStateException(EnablementStep::AWAITING_CONFIRM, $step);
            }

            if ($this->hasCollections()) {
                throw new EnablementException(
                    'Enable blocked: collection definitions exist and collections tenancy is unsupported in SP1.',
                );
            }

            $retrofit = $this->resolveRetrofit();
            $this->store->setPendingTenant($slug, $name);
            $this->store->setStep(EnablementStep::RETROFITTING);

            try {
                $retrofit->run(
                    $slug,
                    $name,
                    $ownerUserUuid,
                    function (string $tenantUuid): void {
                        $this->adoptContributors($tenantUuid);
                    },
                );
            } catch (\Throwable $exception) {
                $this->store->recordFailure(EnablementStep::RETROFITTING, $exception->getMessage());
                return $this->status();
            }

            $this->cacheTransition->purge();
            if (
                !$this->store->compareAndSet(
                    EnablementStep::RETROFITTING,
                    EnablementStep::ENABLING_ENFORCEMENT,
                )
            ) {
                $this->store->recordFailure(
                    $this->store->step(),
                    'Retrofit completion transition lost a CAS race.',
                );
                return $this->status();
            }

            return $this->activateEnforcement();
        });
    }

    public function finalize(): EnablementStatus
    {
        return $this->lock->withLock(function (): EnablementStatus {
            $step = $this->store->step();
            if ($step === EnablementStep::ON) {
                return $this->status();
            }

            if ($step === EnablementStep::RELOADING) {
                if (!$this->store->compareAndSet(EnablementStep::RELOADING, EnablementStep::FINALIZING)) {
                    return $this->status();
                }
                $step = EnablementStep::FINALIZING;
            }

            if ($step !== EnablementStep::FINALIZING) {
                throw new StaleStateException(EnablementStep::RELOADING, $step);
            }

            if (!$this->finalizationProbe->passes($this->context)) {
                if (!$this->store->compareAndSet(EnablementStep::FINALIZING, EnablementStep::RELOADING)) {
                    $this->store->recordFailure(
                        $this->store->step(),
                        'Finalization probe failed and the retry-state transition lost a race.',
                    );
                }
                return $this->status();
            }

            try {
                $this->connection->transaction(function (): void {
                    $this->guard->end();
                    if (!$this->store->compareAndSet(EnablementStep::FINALIZING, EnablementStep::ON)) {
                        throw new EnablementException('Finalization state transition failed; transaction rolled back.');
                    }
                    $this->store->clearPending();
                });
            } catch (\Throwable $exception) {
                $this->guard->refresh();
                $this->store->recordFailure(EnablementStep::FINALIZING, $exception->getMessage());
            }

            return $this->status();
        });
    }

    public function retry(): EnablementStatus
    {
        return $this->lock->withLock(function (): EnablementStatus {
            if ($this->store->step() !== EnablementStep::FAILED) {
                throw new StaleStateException(EnablementStep::FAILED, $this->store->step());
            }

            $failedFrom = $this->store->failedFrom();
            if ($failedFrom === null) {
                throw new EnablementException('The failed enablement operation has no resumable step.');
            }

            $this->store->recordFailureCleared();
            $this->store->setStep($failedFrom);

            return $this->status();
        });
    }

    public function disable(): EnablementStatus
    {
        return $this->lock->withLock(function (): EnablementStatus {
            $step = $this->store->step();
            if ($step === EnablementStep::DISABLED_WIDENED) {
                if ($this->guardPersistedActive()) {
                    $this->settleDisable();
                }
                return $this->status();
            }

            if ($step === EnablementStep::ON) {
                if (!$this->store->compareAndSet(EnablementStep::ON, EnablementStep::DISABLING)) {
                    throw new EnablementException('Enablement state changed underneath disable().');
                }
                $step = EnablementStep::DISABLING;
            }
            if ($step !== EnablementStep::DISABLING) {
                throw new EnablementException(match (true) {
                    $step === EnablementStep::FAILED => 'The last step failed, so workspaces cannot be turned off now. '
                        . self::RETRY,
                    self::isPastConfirm($step) => 'Workspaces are not fully on yet, so they cannot be turned off. '
                        . 'Nothing is lost. ' . self::FINISH,
                    default => 'Workspaces are not on, so there is nothing to turn off.',
                });
            }
            if ($this->disableGates === null || $this->disableProbe === null || $this->cache === null) {
                throw new EnablementException('Disable services are unavailable in this process.');
            }

            if (!$this->guardPersistedActive()) {
                $this->guard->begin();
            }

            try {
                $this->disableGates->assertCanDisable();
            } catch (EnablementException $refusal) {
                try {
                    $this->connection->transaction(function (): void {
                        if (!$this->store->compareAndSet(EnablementStep::DISABLING, EnablementStep::ON)) {
                            throw new EnablementException('Refusal cleanup lost a CAS race.');
                        }
                        $this->store->clearSentinel();
                        $this->guard->end();
                    });
                } catch (\Throwable $exception) {
                    $this->guard->refresh();
                    $this->store->recordFailure(EnablementStep::DISABLING, $exception->getMessage());
                    return $this->status();
                }
                throw $refusal;
            }

            $sentinel = $this->store->sentinelKey();
            if ($sentinel === null) {
                $tenantUuid = $this->flags->defaultTenantUuid();
                if ($tenantUuid === null) {
                    throw new EnablementException('Disable requires a default tenant pointer.');
                }
                $sentinel = 'tenant:' . $tenantUuid . ':render:disable-sentinel:' . bin2hex(random_bytes(8));
                $this->store->setSentinelKey($sentinel);
            }
            $this->cache->set($sentinel, '1', 3600);
            $this->cacheTransition->purge();

            try {
                $this->activation->deactivate();
                $this->connection->transaction(function (): void {
                    // Keys bound to the last workspace go back into the record in the same flip:
                    // the framework refuses a bound key once workspaces stop being enforced, and
                    // turning workspaces on again binds the same keys.
                    $defaultTenantUuid = $this->flags->defaultTenantUuid();
                    if ($this->apiKeyBindings !== null && $defaultTenantUuid !== null) {
                        $this->apiKeyBindings->release($defaultTenantUuid);
                    }
                    $this->flags->put('tenancy.enabled', '0');
                    if (
                        !$this->store->compareAndSet(
                            EnablementStep::DISABLING,
                            EnablementStep::DISABLED_WIDENED,
                        )
                    ) {
                        throw new EnablementException('Disable flip lost a CAS race.');
                    }
                });
            } catch (\Throwable $exception) {
                // Static enforcement hooks survive provider removal in this process. Keep the
                // barrier raised; a fresh boot verifies compatibility mode before lowering it.
                $this->flags->clearCache();
                $this->store->recordFailure(EnablementStep::DISABLING, $exception->getMessage());
            }

            return $this->status();
        });
    }

    public function cancel(): EnablementStatus
    {
        return $this->lock->withLock(function (): EnablementStatus {
            $step = $this->store->step();
            $cancelable = [
                EnablementStep::INSTALLING,
                EnablementStep::AWAITING_INSTALL,
                EnablementStep::ENABLING_EXTENSION,
                EnablementStep::AWAITING_PROVIDER_BOOT,
                EnablementStep::MIGRATING_EXTENSION,
                EnablementStep::AWAITING_CONFIRM,
            ];

            // A failed run is judged by the step it failed at: a failure before the retrofit
            // leaves nothing to undo, so it can be abandoned like the step itself.
            $judged = $step === EnablementStep::FAILED ? $this->store->failedFrom() : $step;
            if (!in_array($judged, $cancelable, true)) {
                throw new EnablementException(match (true) {
                    self::isPastConfirm($judged) => 'This can no longer be cancelled: your content moves into the '
                        . 'first workspace at the confirm step. Nothing is lost. '
                        . ($step === EnablementStep::FAILED ? self::RETRY : self::FINISH),
                    $judged === EnablementStep::OFF => 'There is nothing to cancel: workspaces are off.',
                    default => 'There is nothing to cancel. To turn workspaces off, run php glueful '
                        . 'thallo:tenancy:disable.',
                });
            }

            $this->store->recordFailureCleared();
            $this->store->clearPending();
            $this->store->setStep(EnablementStep::OFF);

            return $this->status();
        });
    }

    /** Between the confirm stage and ON there is no way back, only on. */
    private static function isPastConfirm(?EnablementStep $step): bool
    {
        return in_array($step, [
            EnablementStep::RETROFITTING,
            EnablementStep::ENABLING_ENFORCEMENT,
            EnablementStep::RELOADING,
            EnablementStep::FINALIZING,
        ], true);
    }

    private function hasCollections(): bool
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('collection_definitions')) {
            return false;
        }

        return $this->connection->table('collection_definitions')->count() > 0;
    }

    private function resolveRetrofit(): SchemaRetrofit
    {
        $container = $this->context->getContainer();
        if (!$container->has(TenantProvisioner::class)) {
            throw new RequestResolutionNotReadyException(
                'The tenancy extension is not booted in this process; retrofit cannot run yet.',
            );
        }

        return $container->get(SchemaRetrofit::class);
    }

    /**
     * Give every registered {@see AdoptionContributor} one chance to adopt sentinel rows into the
     * just-provisioned default tenant. {@see SchemaRetrofit::run()} calls this INSIDE the flip —
     * the one transaction that records the widened schema state, with the adoption gate closed —
     * so no resolver ever sees the default tenant before the rows it names are there. A throwing
     * contributor rolls the flip back and fails the step exactly like a failing retrofit
     * (recordFailure via the caller's catch, resumable via retry()). Zero registered contributors
     * is a no-op.
     */
    private function adoptContributors(string $tenantUuid): void
    {
        if ($this->adoptionRegistry === null) {
            return;
        }
        $contributors = $this->adoptionRegistry->all();
        if ($contributors === []) {
            return;
        }

        $runner = $this->resolveContextRunner();
        foreach ($contributors as $contributor) {
            $runner->runAsSystem(fn (): mixed => $contributor->adopt($this->context, $tenantUuid));
        }
    }

    private function resolveContextRunner(): TenantContextRunner
    {
        $container = $this->context->getContainer();
        if (!$container->has(TenantContextRunner::class)) {
            throw new EnablementException(
                'Tenant context runner is unavailable; registered adoption contributors cannot run.',
            );
        }

        return $container->get(TenantContextRunner::class);
    }

    private function activateEnforcement(): EnablementStatus
    {
        try {
            $this->activation->activate();
            $this->activatedHere = true;
            $this->connection->transaction(function (): void {
                $this->flags->put('tenancy.enabled', '1');
                if (
                    !$this->store->compareAndSet(
                        EnablementStep::ENABLING_ENFORCEMENT,
                        EnablementStep::RELOADING,
                    )
                ) {
                    throw new EnablementException('Enforcement activation transition lost a CAS race.');
                }
            });
        } catch (\Throwable $exception) {
            $this->flags->clearCache();
            $this->store->recordFailure(EnablementStep::ENABLING_ENFORCEMENT, $exception->getMessage());
        }

        return $this->status();
    }

    private function guardPersistedActive(): bool
    {
        $this->flags->clearCache();
        return $this->flags->get('tenancy.retrofit_active') === '1';
    }

    private function disabledPairSettled(): bool
    {
        return $this->store->step() === EnablementStep::DISABLED_WIDENED
            && !$this->guardPersistedActive();
    }

    private function settleDisable(): void
    {
        if ($this->disableProbe === null) {
            throw new EnablementException('The disabled-widened verification probe is unavailable.');
        }
        $report = $this->disableProbe->passes();
        if (!$report['ok']) {
            $this->store->recordFailure(
                EnablementStep::DISABLED_WIDENED,
                'Disabled-widened verification failed: ' . json_encode($report, JSON_THROW_ON_ERROR),
            );
            return;
        }

        try {
            $this->connection->transaction(function (): void {
                $this->store->clearSentinel();
                $this->guard->end();
            });
        } catch (\Throwable $exception) {
            $this->guard->refresh();
            $this->store->recordFailure(EnablementStep::DISABLED_WIDENED, $exception->getMessage());
        }
    }
}
