<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Psr\Log\LoggerInterface;
use Thallo\Tenancy\System\SystemFlags;

/**
 * Adoption for an extension that is switched on after the site got its workspaces. Its tables may be
 * new, or hold rows from when the site was a single store; both go through the contributor's own
 * adoption, as they would have in the flip ({@see \Thallo\Tenancy\Retrofit\SchemaRetrofit::run()}).
 * What is missing decides, not the enabled list: that can arrive with a deploy. It runs only while an
 * extension is being switched on, never on a boot or a request.
 */
final class LateAdoption
{
    private const GONE = ['deleted', 'purging'];

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SystemFlags $flags,
        private readonly AdoptionContributorRegistry $contributors,
        private readonly Connection $connection,
        private readonly AdoptionGate $gate,
        private readonly int $gateTimeoutMs = 10000,
    ) {
    }

    /**
     * Does nothing on a site that never had workspaces: the flip adopts there.
     *
     * @return ?string what could not be adopted, for the owner; the extension may be on all the same
     * @param bool $running the extension was on already, so no failure may take it from the site
     * @throws \RuntimeException on any other failure when it was off: nothing was changed, and it can be
     *                           tried again
     */
    public function adopt(string $contributorId, bool $running = false): ?string
    {
        $this->flags->clearCache();
        $workspace = $this->flags->defaultTenantUuid();
        if ($this->flags->schemaState() !== 'widened' || $workspace === null) {
            return null;
        }
        foreach ($this->contributors->all() as $contributor) {
            if ($contributor->id() !== $contributorId) {
                continue;
            }
            try {
                return $this->asSystem(fn (): ?string => $this->run($contributor, $workspace));
            } catch (AdoptionRefusedException $refused) {
                return $this->log($contributorId, $refused->getMessage());
            } catch (\Throwable $e) {
                if ($running) {
                    return $this->log(
                        $contributorId,
                        'It is on as before, but its tables could not be prepared for workspaces, and no row was '
                        . "changed. Run php glueful thallo:capabilities:enable {$contributorId} again. "
                        . $e->getMessage(),
                    );
                }
                throw new \RuntimeException(
                    'Its tables could not be prepared for workspaces, so it stays off and no row was changed. '
                    . $e->getMessage(),
                    previous: $e,
                );
            }
        }

        return null;
    }

    /** @return list<string> what no contributor has adopted, in plain words; empty without workspaces */
    public function unfinished(): array
    {
        if ($this->flags->schemaState() !== 'widened') {
            return [];
        }

        return $this->asSystem(fn (): array => array_values(array_filter(array_map(
            static fn (AdoptionContributor $c): ?string => $c instanceof AdoptsLate ? $c->unfinished() : null,
            $this->contributors->all(),
        ))));
    }

    private function run(AdoptionContributor $contributor, string $workspace): ?string
    {
        $unfinished = $contributor instanceof AdoptsLate ? $contributor->unfinished() : '';
        if ($unfinished === null) {
            return null;
        }
        if (!$this->exists($workspace)) {
            throw new AdoptionRefusedException(trim(
                'The first workspace no longer exists, so nothing could be moved into it. ' . $unfinished,
            ));
        }
        $adopt = fn (): mixed => $this->connection->transaction(
            fn () => $contributor->adopt($this->context, $workspace),
        );
        if (!$contributor instanceof AdoptsLate || !$contributor->closesTheGate()) {
            $adopt();
            return null;
        }
        // This process may hold the gate itself, from its own reads; it has done its work with them.
        $this->gate->release();
        $this->gate->acquireExclusive($this->gateTimeoutMs);
        try {
            $adopt();
        } finally {
            $this->gate->releaseExclusive();
        }

        return null;
    }

    private function exists(string $workspace): bool
    {
        $row = $this->connection->table('tenants')->select(['status'])->where('uuid', $workspace)->first();

        return $row !== null && !in_array($row['status'], self::GONE, true);
    }

    /** @template T @param \Closure(): T $work @return T */
    private function asSystem(\Closure $work): mixed
    {
        $container = $this->context->getContainer();

        return $container->has(TenantContextRunner::class)
            ? $container->get(TenantContextRunner::class)->runAsSystem($work)
            : $work();
    }

    /** The notice, once it is in the log too. */
    private function log(string $contributorId, string $notice): string
    {
        $container = $this->context->getContainer();
        if ($container->has(LoggerInterface::class)) {
            $container->get(LoggerInterface::class)->warning(
                "{$contributorId} was switched on, but not all of its data is in a workspace. "
                . $notice,
            );
        }

        return $notice;
    }
}
