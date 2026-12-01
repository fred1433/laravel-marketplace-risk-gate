<?php

namespace App\Inbound;

/**
 * The marketplace side of an inbound plan request. In this demo the only
 * implementation is SimulatedInboundGateway: no credentials, no network.
 */
interface InboundPlanGateway
{
    /**
     * @return string the remote plan id
     *
     * @throws GatewayRejected when the request was refused before being accepted
     * @throws GatewayTimeout when the response was lost: the request may have been accepted
     */
    public function createInboundPlan(PlanRequest $request): string;

    /**
     * Looks a plan up by the client token sent with the request.
     */
    public function findPlanByClientToken(string $clientToken): ?string;
}
