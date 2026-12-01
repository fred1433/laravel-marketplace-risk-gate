<?php

namespace Tests\Feature\Inbound;

use App\Inbound\InboundOperationPlanner;
use App\Inbound\InboundPlanSubmitter;
use App\Inbound\InboundReconciler;
use App\Inbound\InboundStatus;
use App\Inbound\SimulatedInboundGateway;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Runs on the database configured for the test run: SQLite in memory locally,
 * MariaDB 11.4 in CI. No transaction wrapper, so a second connection sees the
 * same rows.
 */
class InboundPlanSubmitterTest extends TestCase
{
    use DatabaseMigrations;

    private function need(int $id, string $sku, int $quantity, string $date = '2026-11-01'): void
    {
        DB::table('replenishment_needs')->insert([
            'id' => $id, 'sku' => $sku, 'quantity' => $quantity, 'business_date' => $date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function operation(string $key): object
    {
        return DB::table('inbound_operations')->where('operation_key', $key)->first();
    }

    public function test_the_same_operation_delivered_twice_sends_one_request(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $id = (int) $this->operation('need-3')->id;
        $submitter = new InboundPlanSubmitter(new SimulatedInboundGateway);

        $this->assertSame(InboundStatus::SENT, $submitter->submitOne($id, 'worker-a'));
        $this->assertSame('skipped', $submitter->submitOne($id, 'worker-a'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
    }

    public function test_two_workers_on_the_same_operation_send_one_request(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $id = (int) $this->operation('need-3')->id;

        // On MariaDB, worker B uses its own connection.
        $secondConnection = null;
        if (DB::connection()->getDriverName() !== 'sqlite') {
            config(['database.connections.worker_b' => config('database.connections.'.DB::getDefaultConnection())]);
            $secondConnection = 'worker_b';
        }

        $gateway = new SimulatedInboundGateway;
        $workerA = new InboundPlanSubmitter($gateway);
        $workerB = new InboundPlanSubmitter($gateway, $secondConnection);
        $outcomeB = null;
        $gateway->whileInFlight(function () use ($workerB, $id, &$outcomeB) {
            $outcomeB = $workerB->submitOne($id, 'worker-b');
        });

        $this->assertSame(InboundStatus::SENT, $workerA->submitOne($id, 'worker-a'));
        $this->assertSame('skipped', $outcomeB);
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
        $this->assertSame('worker-a', $this->operation('need-3')->claimed_by);
    }

    public function test_two_distinct_operations_on_the_same_sku_are_both_kept(): void
    {
        $this->need(1, 'HR-CJK-NVY-M', 48);
        $this->need(2, 'HR-CJK-NVY-M', 24);
        (new InboundOperationPlanner)->createForDate('2026-11-01');

        (new InboundPlanSubmitter(new SimulatedInboundGateway))->submitPending('worker-a');

        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-1'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-2'));
        $this->assertSame(72, (int) DB::table('simulated_marketplace_plans')->sum('quantity'));
    }

    public function test_accepted_then_answer_lost_goes_to_verification_and_is_never_resent(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $gateway = (new SimulatedInboundGateway)->loseResponseAfterAccepting(1);
        $submitter = new InboundPlanSubmitter($gateway);

        $this->assertSame(['need-3' => InboundStatus::NEEDS_VERIFICATION], $submitter->submitPending('worker-a'));
        $this->assertSame([], $submitter->submitPending('worker-a'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));

        $this->assertSame(['confirmed' => 1, 'released' => 0], (new InboundReconciler($gateway))->run());
        $this->assertSame(InboundStatus::SENT, $this->operation('need-3')->status);
        $this->assertSame($gateway->findPlanByClientToken('need-3'), $this->operation('need-3')->remote_plan_id);
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
    }

    public function test_a_lost_answer_with_no_plan_on_the_other_side_is_released_and_sent_once(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        DB::table('inbound_operations')->update(['status' => InboundStatus::NEEDS_VERIFICATION]);
        $gateway = new SimulatedInboundGateway;

        $this->assertSame(['confirmed' => 0, 'released' => 1], (new InboundReconciler($gateway))->run());
        (new InboundPlanSubmitter($gateway))->submitPending('worker-a');

        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
    }

    public function test_an_operation_left_in_sending_by_a_stopped_worker_is_reconciled_not_resent(): void
    {
        $this->need(1, 'HR-CJK-NVY-M', 48);
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $gateway = new SimulatedInboundGateway;

        // need-3: the plan was accepted, then the worker died before writing it down.
        // need-1: the worker died before the request left.
        $gateway->createInboundPlan(new \App\Inbound\PlanRequest('need-3', 'HR-RCT-OAT-L', 96));
        DB::table('inbound_operations')->update(['status' => InboundStatus::SENDING, 'updated_at' => now()->subMinutes(20)]);

        $this->assertSame(['confirmed' => 1, 'released' => 1], (new InboundReconciler($gateway))->run());
        $this->assertSame(InboundStatus::SENT, $this->operation('need-3')->status);
        $this->assertSame(InboundStatus::PENDING, $this->operation('need-1')->status);

        (new InboundPlanSubmitter($gateway))->submitPending('worker-a');
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-1'));
    }

    public function test_an_operation_in_sending_for_a_few_minutes_is_left_to_its_worker(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        DB::table('inbound_operations')->update(['status' => InboundStatus::SENDING, 'updated_at' => now()->subMinutes(2)]);

        $this->assertSame(['confirmed' => 0, 'released' => 0], (new InboundReconciler(new SimulatedInboundGateway))->run());
        $this->assertSame(InboundStatus::SENDING, $this->operation('need-3')->status);
    }

    public function test_a_refusal_before_acceptance_is_retried_and_sent_once(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $gateway = (new SimulatedInboundGateway)->rejectNext(1);

        $this->assertSame(['need-3' => InboundStatus::SENT], (new InboundPlanSubmitter($gateway))->submitPending('worker-a'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
    }

    public function test_three_refusals_put_the_operation_back_to_pending(): void
    {
        $this->need(3, 'HR-RCT-OAT-L', 96);
        (new InboundOperationPlanner)->createForDate('2026-11-01');
        $gateway = (new SimulatedInboundGateway)->rejectNext(3);
        $submitter = new InboundPlanSubmitter($gateway);

        $this->assertSame(['need-3' => 'rejected'], $submitter->submitPending('worker-a'));
        $this->assertSame(0, SimulatedInboundGateway::acceptedCount('need-3'));
        $this->assertSame(['need-3' => InboundStatus::SENT], $submitter->submitPending('worker-a'));
        $this->assertSame(1, SimulatedInboundGateway::acceptedCount('need-3'));
    }
}
