<?php
declare(strict_types=1);

namespace App\Services;

/** Mode d'exploitation des livraisons, configurable et sans migration. */
final class DeliveryWorkflowMode
{
    public const MANUAL = 'manual';
    public const COURIER = 'courier';

    public function __construct(private readonly string $mode = self::COURIER)
    {
        if (!in_array($mode, [self::MANUAL, self::COURIER], true)) {
            throw new \InvalidArgumentException('Mode de livraison invalide.');
        }
    }

    public function isManual(): bool { return $this->mode === self::MANUAL; }
    public function usesCouriers(): bool { return $this->mode === self::COURIER; }
}
