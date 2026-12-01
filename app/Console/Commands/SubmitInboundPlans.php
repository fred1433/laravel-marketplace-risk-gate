<?php

namespace App\Console\Commands;

use App\Inbound\InboundOperationPlanner;
use App\Inbound\InboundPlanSubmitter;
use Illuminate\Console\Command;

class SubmitInboundPlans extends Command
{
    protected $signature = 'inbound:submit-plans {--worker= : Name of this worker, for the claim}';

    protected $description = 'Create today\'s inbound operations from replenishment needs and send the pending ones';

    public function handle(InboundOperationPlanner $planner, InboundPlanSubmitter $submitter): int
    {
        $businessDate = now('America/New_York')->toDateString();
        $created = $planner->createForDate($businessDate);
        $outcomes = $submitter->submitPending($this->option('worker') ?: gethostname().':'.getmypid());

        $this->line(sprintf('Business date %s: %d operation(s) created, %d processed.', $businessDate, $created, count($outcomes)));
        foreach ($outcomes as $key => $outcome) {
            $this->line("  {$key}: {$outcome}");
        }

        return self::SUCCESS;
    }
}
