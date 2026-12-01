<?php

namespace App\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Settles operations whose answer was lost: asks the marketplace whether a
 * plan exists for the client token. Found: mark it sent. Not found: put it
 * back to pending, which is then safe to send.
 *
 * It also picks up operations left in `sending` for longer than
 * STALE_SENDING_MINUTES: the worker that claimed them stopped before writing
 * the outcome. They are settled the same way, never sent again blindly.
 */
final class InboundReconciler
{
    /** Longer than any request timeout of the submitter, so a live request is never touched. */
    public const STALE_SENDING_MINUTES = 15;

    public function __construct(private readonly InboundPlanGateway $gateway) {}

    /**
     * @return array{confirmed: int, released: int}
     */
    public function run(): array
    {
        $counts = ['confirmed' => 0, 'released' => 0];

        $staleBefore = now()->subMinutes(self::STALE_SENDING_MINUTES);
        $operations = DB::table('inbound_operations')
            ->where('status', InboundStatus::NEEDS_VERIFICATION)
            ->orWhere(fn ($q) => $q->where('status', InboundStatus::SENDING)->where('updated_at', '<', $staleBefore))
            ->orderBy('id')
            ->get();

        foreach ($operations as $operation) {
            $planId = $this->gateway->findPlanByClientToken($operation->operation_key);

            // Conditional on the status read above: a worker that finishes in the
            // meantime keeps its own outcome.
            $updated = DB::table('inbound_operations')->where('id', $operation->id)->where('status', $operation->status)->update([
                'status' => $planId ? InboundStatus::SENT : InboundStatus::PENDING,
                'remote_plan_id' => $planId,
                'updated_at' => now(),
            ]);

            if ($updated === 1) {
                $counts[$planId ? 'confirmed' : 'released']++;
            }
        }

        return $counts;
    }
}
