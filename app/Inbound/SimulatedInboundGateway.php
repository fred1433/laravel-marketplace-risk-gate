<?php

namespace App\Inbound;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Stands in for the marketplace. Every accepted request becomes a row in
 * simulated_marketplace_plans. It does not deduplicate on its own: the
 * worst case is assumed, so any protection has to live in our code.
 */
final class SimulatedInboundGateway implements InboundPlanGateway
{
    private int $timeoutsAfterAccept = 0;

    private int $rejections = 0;

    private ?Closure $duringCall = null;

    /** Accept the next $times requests, then lose the response. */
    public function loseResponseAfterAccepting(int $times = 1): self
    {
        $this->timeoutsAfterAccept = $times;

        return $this;
    }

    /** Refuse the next $times requests before accepting them. */
    public function rejectNext(int $times = 1): self
    {
        $this->rejections = $times;

        return $this;
    }

    /** Runs while a request is in flight, to interleave a second worker. */
    public function whileInFlight(?Closure $callback): self
    {
        $this->duringCall = $callback;

        return $this;
    }

    public function createInboundPlan(PlanRequest $request): string
    {
        if ($this->rejections > 0) {
            $this->rejections--;
            throw new GatewayRejected('Simulated refusal before acceptance.');
        }

        if ($callback = $this->duringCall) {
            $this->duringCall = null;
            $callback($request);
        }

        $id = DB::table('simulated_marketplace_plans')->insertGetId([
            'client_token' => $request->clientToken,
            'sku' => $request->sku,
            'quantity' => $request->quantity,
            'created_at' => now(),
        ]);

        $planId = sprintf('SIM-PLAN-%05d', $id);

        if ($this->timeoutsAfterAccept > 0) {
            $this->timeoutsAfterAccept--;
            throw new GatewayTimeout('Simulated timeout after the plan was accepted.');
        }

        return $planId;
    }

    public function findPlanByClientToken(string $clientToken): ?string
    {
        $id = DB::table('simulated_marketplace_plans')
            ->where('client_token', $clientToken)
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : sprintf('SIM-PLAN-%05d', $id);
    }

    public static function acceptedCount(string $clientToken): int
    {
        return DB::table('simulated_marketplace_plans')->where('client_token', $clientToken)->count();
    }
}
