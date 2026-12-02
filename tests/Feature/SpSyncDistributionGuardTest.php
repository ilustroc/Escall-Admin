<?php

namespace Tests\Feature;

use App\Mail\ReporteGestionesKpInvestMail;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpSyncDistributionGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-24 19:30:00', 'America/Lima'));
        config()->set('mailing.kpinvest_to', ['kp@example.test']);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_weekly_mail_and_drive_are_blocked_when_the_latest_sync_failed(): void
    {
        $this->seedSuccessfulRange('2026-10-19', '2026-10-24');
        $this->insertRun('llamadas', '2026-10-24', 'failed', 0, 0, now()->addSecond());

        $this->artisan('gestiones:mail-kpinvest-weekly')->assertExitCode(1);
        $this->artisan('drive:rpt-gestiones-upload', [
            '--date' => '2026-10-24',
            '--dry-run' => true,
        ])->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_completed_no_changes_allows_distribution_but_warns_that_empty_is_not_authoritative(): void
    {
        $this->seedSuccessfulRange('2026-10-19', '2026-10-24');
        $this->insertRun('gestiones', '2026-10-24', 'completed_no_changes', 0, 0, now()->addSecond());
        $this->insertRun('llamadas', '2026-10-24', 'completed_no_changes', 0, 0, now()->addSeconds(2));

        $this->artisan('gestiones:mail-kpinvest-weekly')
            ->expectsOutputToContain('sin verificación autoritativa')
            ->assertExitCode(0);

        Mail::assertSent(ReporteGestionesKpInvestMail::class, 1);
    }

    private function seedSuccessfulRange(string $from, string $to): void
    {
        $day = Carbon::parse($from, 'America/Lima')->startOfDay();
        $end = Carbon::parse($to, 'America/Lima')->startOfDay();

        while ($day->lessThanOrEqualTo($end)) {
            foreach (['gestiones', 'llamadas'] as $process) {
                $this->insertRun($process, $day->toDateString(), 'completed', 1, 0, now()->subMinute());
            }
            $day->addDay();
        }
    }

    private function insertRun(string $process, string $day, string $status, int $valid, int $local, Carbon $createdAt): void
    {
        $start = Carbon::parse($day, 'America/Lima')->startOfDay();
        DB::table('sp_sync_runs')->insert([
            'id' => (string) Str::uuid(),
            'process' => $process,
            'sync_mode' => 'operational',
            'range_start' => $start->format('Y-m-d H:i:s'),
            'range_end' => $start->copy()->addDay()->format('Y-m-d H:i:s'),
            'fetched_count' => $valid,
            'valid_count' => $valid,
            'local_count' => $local,
            'manifest_verified' => false,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
