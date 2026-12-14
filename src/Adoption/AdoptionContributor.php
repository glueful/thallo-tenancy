<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

use Glueful\Bootstrap\ApplicationContext;

/**
 * A pack's seam into enable-time tenant adoption: after the SP1 schema retrofit widens every owned
 * table and provisions the default tenant, each registered contributor gets one chance to adopt
 * sentinel/singleton rows into that tenant (data a plain additive-column retrofit cannot infer).
 *
 * Invoked inside the retrofit's flip ({@see \Thallo\Tenancy\Retrofit\SchemaRetrofit::run()} step 8):
 * the one transaction that records the widened schema state, with the adoption gate closed — so
 * resolvers switch from the sentinel to the default tenant at the same instant the rows move, and
 * no unit of work that saw the sentinel overlaps the move. A throwing contributor rolls the flip
 * back and fails the step the same way a failing retrofit does (recordFailure(RETROFITTING),
 * resumable via retry()).
 */
interface AdoptionContributor
{
    /** Stable identity for duplicate-registration detection. */
    public function id(): string;

    /**
     * Tenant tables this contributor owns. {@see AdoptionContributorRegistry} registers each with the
     * tenancy backstop, whether the extension that owns it is on or off, and
     * {@see \Thallo\Tenancy\Enablement\FinalizationProbe} verifies that before allowing ON.
     *
     * @return list<string>
     */
    public function tables(): array;

    /**
     * Adopt sentinel rows into $tenantUuid. Runs as trusted system work (no tenant scoping) during
     * RETROFITTING, after the tables have been widened and the default tenant provisioned, inside the
     * transaction that then records the widened state. Runs again, for this contributor alone, when its
     * extension is switched on later ({@see LateAdoption}): other workspaces may have rows by then.
     */
    public function adopt(ApplicationContext $context, string $tenantUuid): void;
}
