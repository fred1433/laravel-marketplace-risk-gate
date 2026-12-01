<?php

namespace App\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Settles operations whose answer was lost: asks the marketplace whether a
 * plan exists for the client token. Found: mark it sent. Not found: put it
 * back to pending, which is then safe to send.
 */
final class InboundReconciler
{
    public function __construct(private readonly InboundPlanGateway $gateway) {}

    /**
     * @return array{confirmed: int, released: int}
     */
    public function run(): array
    {
        $counts = ['confirmed' => 0, 'released' => 0];

        $operations = DB::table('inbound_operations')
            ->where('status', InboundStatus::NEEDS_VERIFICATION)
            ->orderBy('id')
            ->get();

        foreach ($operations as $operation) {
            $planId = $this->gateway->findPlanByClientToken($operation->operation_key);

            DB::table('inbound_operations')->where('id', $operation->id)->update([
                'status' => $planId ? InboundStatus::SENT : InboundStatus::PENDING,
                'remote_plan_id' => $planId,
                'updated_at' => now(),
            ]);

            $counts[$planId ? 'confirmed' : 'released']++;
        }

        return $counts;
    }
}
