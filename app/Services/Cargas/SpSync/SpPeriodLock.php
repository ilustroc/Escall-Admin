<?php

namespace App\Services\Cargas\SpSync;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SpPeriodLock
{
    /** @var array<int, Lock> */
    private array $locks = [];

    public function acquire(string $process, CarbonImmutable $from, CarbonImmutable $exclusiveTo): void
    {
        foreach ($this->days($from, $exclusiveTo) as $day) {
            $lock = Cache::lock(self::name($process, $day), 21600);

            if (! $lock->get()) {
                $this->release();

                throw new SpSyncException(
                    'period_overlap',
                    'Ya existe una sincronización que se solapa con el periodo solicitado.',
                );
            }

            $this->locks[] = $lock;
        }
    }

    public function release(): void
    {
        foreach (array_reverse($this->locks) as $lock) {
            try {
                $lock->release();
            } catch (\Throwable $exception) {
                Log::error('SP sync period lock release failed.', [
                    'exception_class' => $exception::class,
                ]);
            }
        }

        $this->locks = [];
    }

    public static function name(string $process, string $day): string
    {
        return "sp-sync:{$process}:{$day}";
    }

    /** @return array<int, string> */
    private function days(CarbonImmutable $from, CarbonImmutable $exclusiveTo): array
    {
        $days = [];
        $cursor = $from->startOfDay();

        while ($cursor->lessThan($exclusiveTo)) {
            $days[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
        }

        return $days;
    }
}
