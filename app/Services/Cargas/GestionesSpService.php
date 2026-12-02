<?php

namespace App\Services\Cargas;

use App\Services\Cargas\SpSync\SpSyncManifest;
use App\Services\Cargas\SpSync\SpSyncPipeline;
use App\Services\Cargas\SpSync\SpSyncPolicy;
use App\Services\Cargas\SpSync\SpSyncRunStore;
use App\Services\Cargas\SpSync\SpSyncTargetPayload;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOStatement;

class GestionesSpService
{
    public const BATCH_SIZE = 2000;

    /** @var (callable(string, string): iterable<array<string, mixed>)|null */
    private $rowSource;

    private SpSyncPipeline $pipeline;

    /**
     * The optional source is deliberately only an injection seam for isolated
     * tests. Production always streams from the configured `sp` connection.
     *
     * @param (callable(string, string): iterable<array<string, mixed>)|null $rowSource
     */
    public function __construct(?callable $rowSource = null, ?SpSyncPipeline $pipeline = null)
    {
        $this->rowSource = $rowSource;
        $this->pipeline = $pipeline ?? app(SpSyncPipeline::class);
    }

    /** @return array{rows: array<int, array<string, mixed>>, total: int, limit: int} */
    public function preview(string $from, string $to, int $limit = 100): array
    {
        [, , $sourceTo] = $this->validatedRange($from, $to);
        $rows = [];
        $total = 0;

        // Opening the source happens before any local write.
        foreach ($this->source($from, $sourceTo) as $row) {
            $total++;
            $mapped = $this->mapRow($row);

            if ($mapped !== null && count($rows) < $limit) {
                $rows[] = $mapped;
            }
        }

        return compact('rows', 'total', 'limit');
    }

    /** Compatibility entry point used by the manual import controller. */
    public function import(string $from, string $to, ?SpSyncManifest $manifest, ?SpSyncPolicy $policy = null): int
    {
        return $this->sync($from, $to, manifest: $manifest, policy: $policy)['insertados'];
    }

    /**
     * Extracts and validates one inclusive date range into local staging before
     * opening the short transaction that replaces the target period.
     *
     * @return array<string,mixed>
     */
    public function sync(
        string $from,
        string $to,
        bool $dryRun = false,
        bool $allowEmpty = false,
        ?SpSyncManifest $manifest = null,
        ?SpSyncPolicy $policy = null,
    ): array {
        [$fromDate, $toDate, $sourceTo] = $this->validatedRange($from, $to);
        $exclusiveTo = CarbonImmutable::parse($sourceTo, 'America/Lima')->startOfDay();

        set_time_limit(0);
        DB::connection()->disableQueryLog();

        try {
            $result = $this->pipeline->execute(
                process: 'gestiones',
                from: $fromDate->startOfDay(),
                exclusiveTo: $exclusiveTo,
                source: fn (): iterable => $this->source($fromDate->toDateString(), $sourceTo),
                map: fn (array $row): ?array => $this->mapRow($row),
                isWithinRange: fn (array $row): bool => $this->isWithinPeriod($row['fecha_gestion'], $fromDate, $sourceTo),
                promote: function (string $runId, SpSyncRunStore $runs) use ($fromDate, $sourceTo): array {
                    $replaced = $this->deleteLocalPeriod($fromDate, $sourceTo);
                    $promoted = 0;
                    $now = now()->toDateTimeString();

                    $runs->eachPayloadBatch($runId, self::BATCH_SIZE, function (array $batch) use (&$promoted, $now): void {
                        $targetRows = array_map(static fn (array $row): array => array_merge($row, [
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]), $batch);
                        $this->insertBatch($targetRows);
                        $promoted += count($targetRows);
                    });

                    return compact('replaced', 'promoted');
                },
                dryRun: $dryRun,
                allowEmpty: $allowEmpty,
                manifest: $manifest,
                policy: $policy,
                stageLocal: fn (string $runId, SpSyncRunStore $runs, bool $lockForUpdate): int => $this->stageLocalPeriod(
                    $runId,
                    $runs,
                    $fromDate,
                    $sourceTo,
                    $lockForUpdate,
                ),
            );
        } finally {
            $this->releaseConsoleConnections();
        }

        return [
            'run_id' => $result['id'],
            'recuperados' => (int) $result['fetched_count'],
            'validos' => (int) $result['valid_count'],
            'rechazados' => (int) $result['rejected_count'],
            'insertados' => (int) $result['promoted_count'],
            'reemplazados' => (int) $result['replaced_count'],
            'errores' => (int) $result['rejected_count'],
            'estado' => $result['status'],
            'manifiesto_verificado' => (bool) $result['manifest_verified'],
            'modo' => $result['sync_mode'],
            'locales' => (int) ($result['local_count'] ?? 0),
            'faltantes' => (int) ($result['missing_count'] ?? 0),
            'nuevos' => (int) ($result['added_count'] ?? 0),
            'snapshot_id' => $result['snapshot_id'],
            'checksum' => $result['actual_checksum'],
            'periodo' => ['desde' => $fromDate->toDateString(), 'hasta' => $toDate->toDateString()],
            'tiempo' => round(((int) $result['duration_ms']) / 1000, 3),
        ];
    }

    /** @return iterable<array<string, mixed>> */
    private function source(string $from, string $to): iterable
    {
        if ($this->rowSource !== null) {
            return ($this->rowSource)($from, $to);
        }

        $statement = $this->openStatement($from, $to);

        return (function () use ($statement): \Generator {
            try {
                while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                    yield $row;
                }
            } finally {
                $this->closeStatement($statement);
            }
        })();
    }

    protected function openStatement(string $from, string $to): PDOStatement
    {
        $pdo = DB::connection('sp')->getPdo();

        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        $statement = $pdo->prepare('CALL sp_gestiones(?, ?)');
        $statement->execute([$from, $to]);

        return $statement;
    }

    protected function closeStatement(PDOStatement $statement): void
    {
        while ($statement->nextRowset()) {
            // MariaDB can return additional empty rowsets after a CALL.
        }

        $statement->closeCursor();
    }

    /** @param array<int, array<string, mixed>> $batch */
    protected function insertBatch(array $batch): void
    {
        foreach (array_chunk($batch, 250) as $chunk) {
            DB::table('gestiones')->insert($chunk);
        }
    }

    private function deleteLocalPeriod(CarbonImmutable $from, string $exclusiveTo): int
    {
        return DB::table('gestiones')
            ->where('fecha_gestion', '>=', $from->toDateString())
            ->where('fecha_gestion', '<', $exclusiveTo)
            ->delete();
    }

    private function stageLocalPeriod(
        string $runId,
        SpSyncRunStore $runs,
        CarbonImmutable $from,
        string $exclusiveTo,
        bool $lockForUpdate,
    ): int {
        $query = DB::table('gestiones')
            ->where('fecha_gestion', '>=', $from->toDateString())
            ->where('fecha_gestion', '<', $exclusiveTo)
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $count = 0;
        $sequence = 0;
        $query->chunkById(self::BATCH_SIZE, function ($rows) use ($runId, $runs, &$count, &$sequence): void {
            $batch = [];
            foreach ($rows as $row) {
                $payload = SpSyncTargetPayload::gestion($row);
                $count++;
                $sequence++;
                $batch[] = ['sequence' => $sequence, 'payload' => $payload, 'row_checksum' => $runs->rowChecksum($payload)];
            }
            $runs->stageLocal($runId, $batch);
        });

        return $count;
    }

    private function isWithinPeriod(string $date, CarbonImmutable $from, string $exclusiveTo): bool
    {
        return $date >= $from->toDateString() && $date < $exclusiveTo;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} */
    public function validatedRange(string $from, string $to): array
    {
        $fromDate = $this->strictDate($from, 'from');
        $toDate = $this->strictDate($to, 'to');

        if ($toDate->lessThan($fromDate)) {
            throw new \InvalidArgumentException('La fecha --to no puede ser anterior a --from.');
        }

        return [$fromDate, $toDate, $toDate->addDay()->toDateString()];
    }

    private function strictDate(string $value, string $name): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'America/Lima');
        $errors = CarbonImmutable::getLastErrors();

        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new \InvalidArgumentException("La fecha --{$name} debe tener formato YYYY-MM-DD.");
        }

        return $date;
    }

    /** @return array<string, mixed>|null */
    public function mapRow(array $row): ?array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[$this->normalizeKey((string) $key)] = $value;
        }

        $date = $this->date($normalized['fecha_gestion'] ?? $normalized['fecha_de_gestion'] ?? $normalized['fecha_gestion_'] ?? null);
        $dni = $normalized['dni'] ?? $normalized['documento'] ?? null;

        if ($date === null || trim((string) $dni) === '') {
            return null;
        }

        return [
            'fecha_gestion' => $date,
            'dni' => trim((string) $dni),
            'telefono' => $this->cut($normalized['telefono'] ?? $normalized['celular'] ?? null, 25),
            'status' => $this->defaultValue($normalized['status'] ?? $normalized['tipo_de_contacto'] ?? $normalized['contacto'] ?? null, 'NO CONTACTO'),
            'tipificacion' => $this->defaultValue($normalized['tipificacion'] ?? $normalized['tipo_de_resultado'] ?? $normalized['resultado'] ?? null, 'NO CONTESTA'),
            'observacion' => $this->cut($normalized['observacion'] ?? $normalized['obs'] ?? null, 500),
            'fecha_pago' => $this->date($normalized['fecha_pago'] ?? null),
            'monto_pago' => $this->integer($normalized['monto_pago'] ?? $normalized['montopago'] ?? null),
            'nombre' => $this->cut($normalized['nombre'] ?? $normalized['agente'] ?? $normalized['usuario'] ?? null, 150),
        ];
    }

    private function normalizeKey(string $key): string
    {
        $key = mb_strtolower($key, 'UTF-8');
        $key = strtr($key, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
        $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';

        return trim($key, '_');
    }

    private function defaultValue(mixed $value, string $default): string
    {
        $value = trim((string) $value);

        return $value === '' ? $default : $value;
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = trim((string) ($value ?? ''));
        if ($value === '' || in_array($value, ['0000-00-00', '00/00/0000', '00000000'], true)) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?$/', $value)) {
            $date = substr($value, 0, 10);

            try {
                $parsed = new \DateTimeImmutable($date);
                $year = (int) $parsed->format('Y');

                return $year >= 1900 && $year <= 2100 ? $parsed->format('Y-m-d') : null;
            } catch (\Throwable) {
                return null;
            }
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches)) {
            $year = (int) $matches[3];
            $month = (int) $matches[2];
            $day = (int) $matches[1];

            if ($year >= 1900 && $year <= 2100 && checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return null;
    }

    private function integer(mixed $value): ?int
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '' || $value === '?' || $value === '-') {
            return null;
        }

        $value = preg_replace('/[^\d\-]/', '', $value) ?? '';

        return $value !== '' && is_numeric($value) ? (int) $value : null;
    }

    private function cut(mixed $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    private function releaseConsoleConnections(): void
    {
        if (app()->runningInConsole() && DB::connection()->getDriverName() !== 'sqlite') {
            DB::disconnect(config('database.default'));
            DB::disconnect('sp');
        }
    }
}
