<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

use Glueful\Extensions\Contracts\Tenancy\TenantTableRegistry;

/**
 * Mirrors {@see \Thallo\Tenancy\Purge\PurgeResourceRegistry}'s registration shape.
 *
 * With workspaces on, a contributor's tables come under enforcement as it joins. The extension that
 * owns them registers them too, but only while it is switched on, and a contributor joins as soon as
 * its package is installed. Without this, the tables of an extension that is off (which may hold rows
 * from when it was on) were outside enforcement, and turning workspaces on waited for them for ever.
 */
final class AdoptionContributorRegistry
{
    /** @var array<string, AdoptionContributor> */
    private array $contributors = [];

    /** @param ?TenantTableRegistry $enforced the enforced tables; null while workspaces are off */
    public function __construct(private readonly ?TenantTableRegistry $enforced = null)
    {
    }

    public function register(AdoptionContributor $contributor): void
    {
        if (isset($this->contributors[$contributor->id()])) {
            throw new \LogicException("Duplicate adoption contributor '{$contributor->id()}'.");
        }
        $this->contributors[$contributor->id()] = $contributor;
        $this->enforced?->register($contributor->tables());
    }

    /** @return list<AdoptionContributor> */
    public function all(): array
    {
        return array_values($this->contributors);
    }
}
