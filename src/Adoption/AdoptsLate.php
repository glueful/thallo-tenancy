<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

/** A contributor that can tell what its adoption has still to do, on a site that has workspaces. */
interface AdoptsLate extends AdoptionContributor
{
    /**
     * What is not adopted, in plain words for the owner of the site; null when nothing is. Read from
     * the database as it is, and called in system context.
     */
    public function unfinished(): ?string;

    /** Whether work that may be using these tables has to end before rows move ({@see AdoptionGate}). */
    public function closesTheGate(): bool;
}
