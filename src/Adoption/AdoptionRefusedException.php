<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

/**
 * What has no workspace cannot join the first one as things are, and trying again will not help:
 * rows on both sides, or rights the database user lacks. Nothing was changed. An extension switched on
 * later is on all the same ({@see LateAdoption}), so the message says what that leaves, in plain words.
 * Any other failure is thrown as it is, and the extension stays off.
 */
class AdoptionRefusedException extends \RuntimeException
{
}
