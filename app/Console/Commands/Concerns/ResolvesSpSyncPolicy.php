<?php

namespace App\Console\Commands\Concerns;

use App\Services\Cargas\SpSync\SpSyncManifest;
use App\Services\Cargas\SpSync\SpSyncPolicy;

trait ResolvesSpSyncPolicy
{
    /** @return array{0:SpSyncPolicy,1:?SpSyncManifest} */
    private function resolveSyncPolicy(): array
    {
        $mode = trim((string) ($this->option('mode') ?: config('sp_sync.mode', SpSyncPolicy::MANIFEST)));

        if ($mode === SpSyncPolicy::MANIFEST) {
            if ($this->option('allow-source-loss') || $this->option('confirm-source-loss') !== null || $this->option('change-reference') !== null) {
                throw new \InvalidArgumentException('La autorización de pérdidas solo se admite con --mode=operational.');
            }

            return [
                SpSyncPolicy::manifest(),
                SpSyncManifest::fromInputs(
                    $this->option('expected-count'),
                    $this->option('manifest-reference'),
                    $this->option('expected-checksum'),
                ),
            ];
        }

        if ($mode !== SpSyncPolicy::OPERATIONAL) {
            throw new \InvalidArgumentException('--mode debe ser manifest u operational.');
        }

        if ($this->option('expected-count') !== null || $this->option('expected-checksum') !== null || $this->option('manifest-reference') !== null) {
            throw new \InvalidArgumentException('El modo operational no acepta datos de manifiesto; no se generan manifiestos a partir de la extracción.');
        }

        if ($this->option('allow-empty') || $this->option('confirm-empty') !== null) {
            throw new \InvalidArgumentException('El reemplazo vacío solo puede autorizarse con un manifiesto autoritativo verificado.');
        }

        $allowSourceLoss = (bool) $this->option('allow-source-loss');
        if ($allowSourceLoss && $this->option('confirm-source-loss') !== 'REEMPLAZAR-CON-PERDIDAS') {
            throw new \InvalidArgumentException('La autorización requiere --confirm-source-loss=REEMPLAZAR-CON-PERDIDAS.');
        }

        if (! $allowSourceLoss && ($this->option('confirm-source-loss') !== null || $this->option('change-reference') !== null)) {
            throw new \InvalidArgumentException('--confirm-source-loss y --change-reference requieren --allow-source-loss.');
        }

        return [SpSyncPolicy::operational($allowSourceLoss, $this->option('change-reference')), null];
    }
}
