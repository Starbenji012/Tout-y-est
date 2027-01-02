<?php

declare(strict_types=1);

namespace App\Services;

/** Single source of truth for newly created administrator invitation links. */
final class AdminInvitationPolicy
{
    public const VALIDITY_HOURS = 24;

    public static function validityLabel(): string
    {
        return self::VALIDITY_HOURS . ' heures';
    }
}
