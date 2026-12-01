<?php

namespace App\Console\Commands;

use App\Inbound\InboundReconciler;
use Illuminate\Console\Command;

class ReconcileInboundPlans extends Command
{
    protected $signature = 'inbound:reconcile';

    protected $description = 'Settle inbound operations whose answer was lost, without sending anything again';

    public function handle(InboundReconciler $reconciler): int
    {
        $counts = $reconciler->run();
        $this->line(sprintf('%d confirmed on the marketplace side, %d released back to pending.', $counts['confirmed'], $counts['released']));

        return self::SUCCESS;
    }
}
