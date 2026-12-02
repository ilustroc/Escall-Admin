<?php

namespace App\Services\Cargas\SpSync;

final readonly class SpSyncPolicy
{
    public const MANIFEST = 'manifest';

    public const OPERATIONAL = 'operational';

    public function __construct(
        public string $mode,
        public bool $allowSourceLoss = false,
        public ?string $changeReference = null,
    ) {
        if (! in_array($mode, [self::MANIFEST, self::OPERATIONAL], true)) {
            throw new \InvalidArgumentException('El modo de sincronización debe ser manifest u operational.');
        }

        if ($allowSourceLoss && $mode !== self::OPERATIONAL) {
            throw new \InvalidArgumentException('La autorización de pérdidas solo aplica al modo operational.');
        }

        if ($allowSourceLoss && ($changeReference === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,254}$/', $changeReference) !== 1)) {
            throw new \InvalidArgumentException('La autorización de pérdidas requiere una referencia técnica válida.');
        }

        if (! $allowSourceLoss && $changeReference !== null) {
            throw new \InvalidArgumentException('La referencia de cambio solo se admite al autorizar pérdidas.');
        }
    }

    public static function manifest(): self
    {
        return new self(self::MANIFEST);
    }

    public static function operational(bool $allowSourceLoss = false, ?string $changeReference = null): self
    {
        return new self(self::OPERATIONAL, $allowSourceLoss, $changeReference);
    }
}
