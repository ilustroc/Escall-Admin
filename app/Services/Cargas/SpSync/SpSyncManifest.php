<?php

namespace App\Services\Cargas\SpSync;

final readonly class SpSyncManifest
{
    public static function fromInputs(
        int|string|null $expectedCount,
        ?string $reference,
        ?string $expectedChecksum = null,
    ): ?self {
        $countProvided = $expectedCount !== null && $expectedCount !== '';
        $referenceProvided = $reference !== null && trim($reference) !== '';
        $checksumProvided = $expectedChecksum !== null && trim($expectedChecksum) !== '';

        if (! $countProvided && ! $referenceProvided && ! $checksumProvided) {
            return null;
        }

        if (! $countProvided || ! $referenceProvided) {
            throw new \InvalidArgumentException('El total autoritativo y la referencia del manifiesto deben indicarse juntos.');
        }

        if (filter_var($expectedCount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new \InvalidArgumentException('El total autoritativo debe ser un entero mayor o igual que cero.');
        }

        return new self(
            expectedCount: (int) $expectedCount,
            reference: trim((string) $reference),
            expectedChecksum: $checksumProvided ? trim((string) $expectedChecksum) : null,
        );
    }

    public function __construct(
        public int $expectedCount,
        public string $reference,
        public ?string $expectedChecksum = null,
    ) {
        if ($expectedCount < 0) {
            throw new \InvalidArgumentException('El total autoritativo no puede ser negativo.');
        }

        if (trim($reference) === '') {
            throw new \InvalidArgumentException('La referencia del manifiesto es obligatoria.');
        }

        if (mb_strlen($reference) > 255) {
            throw new \InvalidArgumentException('La referencia del manifiesto no puede superar 255 caracteres.');
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,254}$/', $reference) !== 1) {
            throw new \InvalidArgumentException('La referencia del manifiesto debe ser un identificador técnico sin espacios.');
        }

        if ($expectedChecksum !== null && preg_match('/^[a-f0-9]{64}$/i', $expectedChecksum) !== 1) {
            throw new \InvalidArgumentException('El checksum autoritativo debe ser SHA-256 hexadecimal.');
        }
    }

    public function checksum(): ?string
    {
        return $this->expectedChecksum === null ? null : mb_strtolower($this->expectedChecksum);
    }
}
