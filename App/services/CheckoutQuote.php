<?php
declare(strict_types=1);
namespace App\Services;

/** Même représentation des montants affichés et de ceux verrouillés à la création. */
final class CheckoutQuote
{
    public static function fingerprint(array $lines, int $zone, int $shipping, string $rate): string
    {
        usort($lines, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $rate = str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate;
        return hash('sha256', json_encode([$lines, $zone, $shipping, $rate], JSON_THROW_ON_ERROR));
    }
}
