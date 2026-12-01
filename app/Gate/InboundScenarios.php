<?php

namespace App\Gate;

use App\Inbound\InboundOperationPlanner;
use App\Inbound\InboundPlanSubmitter;
use App\Inbound\InboundReconciler;
use App\Inbound\SimulatedInboundGateway;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Replays the situations that send an inbound plan request twice, against the
 * checked-out code, with a simulated marketplace that does not deduplicate.
 * Each scenario records how many plans the marketplace accepted per operation.
 */
final class InboundScenarios
{
    public const NAMES = [
        'same_operation_delivered_twice',
        'two_workers_same_operation',
        'two_distinct_operations_same_sku',
        'accepted_then_response_lost',
        'dst_fall_back_2026_11_01',
    ];

    public function run(SampleDataset $dataset): array
    {
        $results = [];
        foreach (self::NAMES as $name) {
            $this->reset($dataset);
            $results[$name] = $this->{$this->method($name)}();
        }
        $this->reset($dataset);

        return $results;
    }

    private function method(string $name): string
    {
        return lcfirst(str_replace('_', '', ucwords($name, '_')));
    }

    private function reset(SampleDataset $dataset): void
    {
        Carbon::setTestNow();
        DB::table('simulated_marketplace_plans')->delete();
        DB::table('inbound_operations')->delete();
        DB::table('replenishment_needs')->delete();

        foreach ($dataset->inboundNeeds as $need) {
            DB::table('replenishment_needs')->insert([
                'id' => $need['id'],
                'sku' => $need['sku'],
                'quantity' => $need['quantity'],
                'business_date' => $need['business_date'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** Operation for need 3 only, the way a single job would carry it. */
    private function singleOperation(): int
    {
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        DB::table('inbound_operations')->where('operation_key', '!=', 'need-3')->delete();

        return (int) DB::table('inbound_operations')->where('operation_key', 'need-3')->value('id');
    }

    private function sameOperationDeliveredTwice(): array
    {
        $id = $this->singleOperation();
        $submitter = new InboundPlanSubmitter(new SimulatedInboundGateway);
        $outcomes = [$submitter->submitOne($id, 'worker-a'), $submitter->submitOne($id, 'worker-a')];

        return $this->snapshot(['need-3'], ['outcomes' => $outcomes]);
    }

    private function twoWorkersSameOperation(): array
    {
        $id = $this->singleOperation();
        $gateway = new SimulatedInboundGateway;
        $workerA = new InboundPlanSubmitter($gateway);
        $workerB = new InboundPlanSubmitter($gateway);

        // Worker B runs while worker A's request is in flight.
        $outcomeB = null;
        $gateway->whileInFlight(function () use ($workerB, $id, &$outcomeB) {
            $outcomeB = $workerB->submitOne($id, 'worker-b');
        });
        $outcomeA = $workerA->submitOne($id, 'worker-a');

        return $this->snapshot(['need-3'], ['outcomes' => ['worker-a' => $outcomeA, 'worker-b' => $outcomeB]]);
    }

    private function twoDistinctOperationsSameSku(): array
    {
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        DB::table('inbound_operations')->where('operation_key', 'need-3')->delete();
        (new InboundPlanSubmitter(new SimulatedInboundGateway))->submitPending('worker-a');

        return $this->snapshot(['need-1', 'need-2']);
    }

    private function acceptedThenResponseLost(): array
    {
        $id = $this->singleOperation();
        $gateway = (new SimulatedInboundGateway)->loseResponseAfterAccepting(1);
        $outcome = (new InboundPlanSubmitter($gateway))->submitOne($id, 'worker-a');
        $statusAfterSubmit = DB::table('inbound_operations')->where('id', $id)->value('status');
        $plansAfterSubmit = SimulatedInboundGateway::acceptedCount('need-3');

        (new InboundReconciler($gateway))->run();

        return $this->snapshot(['need-3'], [
            'outcomes' => [$outcome],
            'status_after_submit' => $statusAfterSubmit,
            'plans_after_submit' => $plansAfterSubmit,
        ]);
    }

    private function dstFallBack20261101(): array
    {
        $event = $this->scheduledEvent('inbound:submit-plans');
        $gateway = new SimulatedInboundGateway;
        $dueAt = [];

        // 04:00 to 07:59 UTC covers 00:00 to 02:59 New York time on both sides of the fall back.
        $minute = Carbon::parse('2026-11-01 04:00:00', 'UTC');
        $end = Carbon::parse('2026-11-01 08:00:00', 'UTC');
        while ($minute->lt($end)) {
            Carbon::setTestNow($minute);
            if ($event->isDue(app())) {
                $dueAt[] = $minute->toIso8601ZuluString();
                (new InboundOperationPlanner)->createForDate(now('America/New_York')->toDateString());
                (new InboundPlanSubmitter($gateway))->submitPending('scheduler');
            }
            $minute = $minute->copy()->addMinute();
        }
        Carbon::setTestNow();

        return $this->snapshot(['need-1', 'need-2', 'need-3'], ['scheduler_due_at_utc' => $dueAt]);
    }

    private function scheduledEvent(string $command): Event
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, $command)) {
                return $event;
            }
        }

        throw new RuntimeException("No scheduled event runs {$command}.");
    }

    /**
     * @param  list<string>  $expectedKeys  operations that must end with exactly one accepted plan
     */
    private function snapshot(array $expectedKeys, array $extra = []): array
    {
        $operations = [];
        foreach (DB::table('inbound_operations')->orderBy('id')->get() as $op) {
            $operations[$op->operation_key] = [
                'sku' => $op->sku,
                'quantity' => (int) $op->quantity,
                'status' => $op->status,
                'accepted_plans' => SimulatedInboundGateway::acceptedCount($op->operation_key),
            ];
        }

        $stray = DB::table('simulated_marketplace_plans')
            ->whereNotIn('client_token', array_keys($operations))
            ->count();

        return array_merge([
            'expected_operations' => $expectedKeys,
            'operations' => $operations,
            'plans_without_operation' => $stray,
        ], $extra);
    }
}
