<?php

use Illuminate\Support\Facades\Schedule;

// Laravel's docs warn that a timezone with daylight saving time can make a task
// run twice or not at all. The planner keys operations by need, not by run, so a
// second run on the fall-back night creates nothing (see InboundDaylightSavingTest).
Schedule::command('inbound:submit-plans')
    ->name('inbound-submit-plans')
    ->dailyAt('01:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('inbound:reconcile')
    ->name('inbound-reconcile')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();
