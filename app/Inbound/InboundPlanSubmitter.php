<?php

namespace App\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Sends pending inbound operations to the marketplace, one request per operation.
 *
 * Two rules keep a request from going out twice:
 *  - an operation is claimed with a conditional update (pending -> sending)
 *    before anything is sent, so a second worker or a redelivered job skips it;
 *  - when the answer is lost, the operation goes to needs_verification and is
 *    reconciled by InboundReconciler. It is never sent again blindly.
 */
final class InboundPlanSubmitter
{
    /**
     * @param  string|null  $connection  database connection, so tests can run two workers on two connections
     */
    public function __construct(
        private readonly InboundPlanGateway $gateway,
        private readonly ?string $connection = null,
    ) {}

    /**
     * @return array<string, string> operation key => outcome
     */
    public function submitPending(string $worker): array
    {
        $ids = $this->table('inbound_operations')
            ->where('status', InboundStatus::PENDING)
            ->orderBy('id')
            ->pluck('operation_key', 'id');

        $outcomes = [];
        foreach ($ids as $id => $key) {
            $outcomes[$key] = $this->submitOne((int) $id, $worker);
        }

        return $outcomes;
    }

    public function submitOne(int $operationId, string $worker): string
    {
        $claimed = $this->table('inbound_operations')
            ->where('id', $operationId)
            ->where('status', InboundStatus::PENDING)
            ->update([
                'status' => InboundStatus::SENDING,
                'claimed_by' => $worker,
                'attempts' => DB::connection($this->connection)->raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return 'skipped';
        }

        $operation = $this->table('inbound_operations')->where('id', $operationId)->first();
        $request = new PlanRequest($operation->operation_key, $operation->sku, (int) $operation->quantity);

        try {
            // Retry only a transient refusal that comes before acceptance
            // (throttled, service unavailable): nothing was created, so sending
            // again is safe. A timeout may hide an accepted plan: it goes to
            // needs_verification and inbound:reconcile settles it, so a slow
            // answer is never sent twice.
            $planId = retry(3, fn () => $this->gateway->createInboundPlan($request), 200, fn ($e) => $e instanceof GatewayRejected);
        } catch (GatewayRejected) {
            $this->setStatus($operationId, InboundStatus::PENDING);

            return 'rejected';
        } catch (GatewayTimeout) {
            $this->setStatus($operationId, InboundStatus::NEEDS_VERIFICATION);

            return InboundStatus::NEEDS_VERIFICATION;
        }

        $this->table('inbound_operations')->where('id', $operationId)->update([
            'status' => InboundStatus::SENT,
            'remote_plan_id' => $planId,
            'updated_at' => now(),
        ]);

        return InboundStatus::SENT;
    }

    private function table(string $name): \Illuminate\Database\Query\Builder
    {
        return DB::connection($this->connection)->table($name);
    }

    private function setStatus(int $operationId, string $status): void
    {
        $this->table('inbound_operations')->where('id', $operationId)->update([
            'status' => $status,
            'updated_at' => now(),
        ]);
    }
}
