<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Adoption;

/**
 * What has no workspace cannot join the first one as things are, and trying again will not help:
 * rows on both sides, or rights the database user lacks. Nothing was changed. An extension switched on
 * later is on all the same ({@see LateAdoption}), so the message says what that leaves, in plain words.
 * After any other failure an extension that was off stays off, and one that was on stays on.
 */
class AdoptionRefusedException extends \RuntimeException
{
}
