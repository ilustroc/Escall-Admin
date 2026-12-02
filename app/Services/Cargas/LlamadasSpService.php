<?php

namespace App\Services\Cargas;

use App\Services\Cargas\SpSync\SpSyncManifest;
use App\Services\Cargas\SpSync\SpSyncPipeline;
use App\Services\Cargas\SpSync\SpSyncPolicy;
use App\Services\Cargas\SpSync\SpSyncRunStore;
use App\Services\Cargas\SpSync\SpSyncTargetPayload;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOStatement;

class LlamadasSpService
{
    public const BATCH_SIZE = 2000;

    /** @var (callable(string, string): iterable<array<string, mixed>)|null */
    private $rowSource;

    private SpSyncPipeline $pipeline;

    /**
     * The optional source is deliberately limited to tests. Production always
     * streams directly from the remote stored procedure.
     *
     * @param (callable(string, string): iterable<array<string, mixed>)|null $rowSource
     */
    public function __construct(?callable $rowSource = null, ?SpSyncPipeline $pipeline = null)
    {
        $this->rowSource = $rowSource;
        $this->pipeline = $pipeline ?? app(SpSyncPipeline::class);
    }

    /**
     * Synchronizes one semi-open interval [from, to) through isolated staging.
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
        [$fromDate, $toDate] = $this->validatedRange($from, $to);
        set_time_limit(0);
        DB::connection()->disableQueryLog();

        try {
            $result = $this->pipeline->execute(
                process: 'llamadas',
                from: $fromDate,
                exclusiveTo: $toDate,
                source: fn (): iterable => $this->streamRows($fromDate->format('Y-m-d H:i:s'), $toDate->format('Y-m-d H:i:s')),
                map: fn (array $row): ?array => $this->mapRow($row),
                isWithinRange: fn (array $row): bool => $this->isWithinRange($row['fecha_gestion'], $fromDate, $toDate),
                promote: function (string $runId, SpSyncRunStore $runs) use ($fromDate, $toDate): array {
                    $replaced = $this->deleteLocalPeriod($fromDate, $toDate);
                    $promoted = 0;

                    $runs->eachPayloadBatch($runId, self::BATCH_SIZE, function (array $batch) use (&$promoted): void {
                        $this->insertBatch($batch);
                        $promoted += count($batch);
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
                    $toDate,
                    $lockForUpdate,
                ),
            );
        } finally {
            $this->releaseConsoleConnections();
        }

        return [
            'run_id' => $result['id'],
            'obtenidos' => (int) $result['fetched_count'],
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
            'rango' => [
                'desde' => $fromDate->format('Y-m-d H:i:s'),
                'hasta' => $toDate->format('Y-m-d H:i:s'),
            ],
            'tiempo' => round(((int) $result['duration_ms']) / 1000, 3),
        ];
    }

    /** @param array<int, array<string,mixed>> $batch */
    protected function insertBatch(array $batch): void
    {
        foreach (array_chunk($batch, 250) as $chunk) {
            DB::table('llamadas')->insert($chunk);
        }
    }

    private function deleteLocalPeriod(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return DB::table('llamadas')
            ->where('fecha_gestion', '>=', $from->format('Y-m-d H:i:s'))
            ->where('fecha_gestion', '<', $to->format('Y-m-d H:i:s'))
            ->delete();
    }

    private function stageLocalPeriod(
        string $runId,
        SpSyncRunStore $runs,
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $lockForUpdate,
    ): int {
        $query = DB::table('llamadas')
            ->where('fecha_gestion', '>=', $from->format('Y-m-d H:i:s'))
            ->where('fecha_gestion', '<', $to->format('Y-m-d H:i:s'))
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $count = 0;
        $sequence = 0;
        $query->chunkById(self::BATCH_SIZE, function ($rows) use ($runId, $runs, &$count, &$sequence): void {
            $batch = [];
            foreach ($rows as $row) {
                $payload = SpSyncTargetPayload::llamada($row);
                $count++;
                $sequence++;
                $batch[] = ['sequence' => $sequence, 'payload' => $payload, 'row_checksum' => $runs->rowChecksum($payload)];
            }
            $runs->stageLocal($runId, $batch);
        });

        return $count;
    }

    /** @return Generator<int, array<string, mixed>> */
    protected function streamRows(string $from, string $to): Generator
    {
        if ($this->rowSource !== null) {
            foreach (($this->rowSource)($from, $to) as $row) {
                yield $row;
            }

            return;
        }

        $statement = $this->openStatement($from, $to);

        try {
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                yield $row;
            }
        } finally {
            $this->closeStatement($statement);
        }
    }

    protected function openStatement(string $from, string $to): PDOStatement
    {
        $pdo = DB::connection('sp')->getPdo();

        // MySQL/MariaDB streams the result instead of buffering it in PHP.
        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        $statement = $pdo->prepare('CALL ESCALL.sp_gestiones_nc(?, ?)');
        $statement->execute([$from, $to]);

        return $statement;
    }

    protected function closeStatement(PDOStatement $statement): void
    {
        while ($statement->nextRowset()) {
            // MariaDB can return additional empty result sets after CALL.
        }

        $statement->closeCursor();
    }

    /** @return array<string, mixed>|null */
    public function mapRow(array $row): ?array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[$this->normalizeKey((string) $key)] = $value;
        }

        $fechaGestion = $this->dateTime($normalized['fecha_gestion'] ?? null);
        if ($fechaGestion === null) {
            return null;
        }

        return [
            'fecha_gestion' => $fechaGestion,
            'fecha_inicio' => $this->dateTime($normalized['fecha_inicio'] ?? null),
            'fecha_final' => $this->dateTime($normalized['fecha_final'] ?? null),
            'documento' => $this->text($normalized['documento'] ?? null, 30),
            // Never trim or truncate cuenta: it can contain several accounts and line breaks.
            'cuenta' => $this->preservedText($normalized['cuenta'] ?? null),
            'telefono' => $this->text($normalized['telefono'] ?? null, 30),
            'variable' => $this->text($normalized['variable'] ?? null, 255),
            'cliente' => $this->text($normalized['cliente'] ?? null, 255),
            'cartera' => $this->text($normalized['cartera'] ?? null, 150),
            'campana' => $this->text($normalized['campana'] ?? null, 255),
            'codigo_estado' => $this->text($normalized['codigo_estado'] ?? null, 30),
            'resultado' => $this->text($normalized['resultado'] ?? null, 150),
            'tipo_gestion' => $this->text($normalized['tipo_gestion'] ?? null, 150),
            'observacion' => $this->preservedText($normalized['observacion'] ?? null),
            'usuario' => $this->text($normalized['usuario'] ?? null, 100),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function validatedRange(string $from, string $to): array
    {
        $fromDate = $this->strictDateTime($from, 'from');
        $toDate = $this->strictDateTime($to, 'to');

        if ($fromDate->greaterThanOrEqualTo($toDate)) {
            throw new \InvalidArgumentException('La fecha --from debe ser anterior a --to.');
        }

        return [$fromDate, $toDate];
    }

    private function strictDateTime(string $value, string $name): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $value, 'America/Lima');
        $errors = CarbonImmutable::getLastErrors();

        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value
        ) {
            throw new \InvalidArgumentException("La fecha --{$name} debe tener formato YYYY-MM-DD HH:MM:SS.");
        }

        return $date;
    }

    private function isWithinRange(string $date, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        $value = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $date, 'America/Lima');

        return $value !== false && $value->greaterThanOrEqualTo($from) && $value->lessThan($to);
    }

    private function dateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $value = trim((string) ($value ?? ''));
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d\\TH:i:s'] as $format) {
            $date = CarbonImmutable::createFromFormat($format, $value, 'America/Lima');
            $errors = CarbonImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    private function normalizeKey(string $key): string
    {
        $key = mb_strtolower($key, 'UTF-8');
        $key = strtr($key, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
        $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';

        return trim($key, '_');
    }

    private function text(mixed $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    private function preservedText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    private function releaseConsoleConnections(): void
    {
        if (app()->runningInConsole() && DB::connection()->getDriverName() !== 'sqlite') {
            DB::disconnect(config('database.default'));
            DB::disconnect('sp');
        }
    }
}
