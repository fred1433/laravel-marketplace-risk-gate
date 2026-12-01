<?php

namespace Tests\Feature\Inbound;

use App\Inbound\InboundPlanGateway;
use App\Inbound\SimulatedInboundGateway;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The real schedule from routes/console.php, walked minute by minute.
 */
class InboundDaylightSavingTest extends TestCase
{
    use DatabaseMigrations;

    private function event(): Event
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'inbound:submit-plans')) {
                return $event;
            }
        }
        $this->fail('inbound:submit-plans is not scheduled.');
    }

    /** @return list<string> UTC minutes at which the task is due */
    private function walk(string $fromUtc, string $toUtc, bool $runIt = false): array
    {
        $event = $this->event();
        $due = [];
        $minute = Carbon::parse($fromUtc, 'UTC');
        while ($minute->lt(Carbon::parse($toUtc, 'UTC'))) {
            Carbon::setTestNow($minute);
            if ($event->isDue(app())) {
                $due[] = $minute->format('H:i');
                if ($runIt) {
                    Artisan::call('inbound:submit-plans', ['--worker' => 'scheduler']);
                }
            }
            $minute = $minute->copy()->addMinute();
        }
        Carbon::setTestNow();

        return $due;
    }

    public function test_the_task_is_due_twice_on_the_fall_back_night(): void
    {
        // 01:30 EDT is 05:30 UTC, 01:30 EST is 06:30 UTC.
        $this->assertSame(['05:30', '06:30'], $this->walk('2026-11-01 04:00', '2026-11-01 08:00'));
    }

    public function test_the_task_is_due_once_on_an_ordinary_night(): void
    {
        $this->assertSame(['06:30'], $this->walk('2026-11-02 04:00', '2026-11-02 08:00'));
    }

    public function test_both_runs_of_the_fall_back_night_send_one_plan_per_need(): void
    {
        $this->app->instance(InboundPlanGateway::class, new SimulatedInboundGateway);
        foreach ([[1, 'HR-CJK-NVY-M', 48], [2, 'HR-CJK-NVY-M', 24], [3, 'HR-RCT-OAT-L', 96]] as [$id, $sku, $qty]) {
            DB::table('replenishment_needs')->insert([
                'id' => $id, 'sku' => $sku, 'quantity' => $qty, 'business_date' => '2026-11-01',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->walk('2026-11-01 04:00', '2026-11-01 08:00', runIt: true);

        $this->assertSame(3, DB::table('inbound_operations')->count());
        foreach (['need-1', 'need-2', 'need-3'] as $key) {
            $this->assertSame(1, SimulatedInboundGateway::acceptedCount($key), $key);
        }
    }
}
