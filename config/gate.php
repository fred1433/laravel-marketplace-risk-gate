<?php

// Risk gate rules. Plain PHP with no env() calls, so the Claude Code hooks can
// read the same lists. Any change to this file needs a separate review.

return [

    // Written into every report. The release check refuses a report made under another version.
    'rules_version' => '2.0.0',

    // The fictional catalog every run uses, base and proposed code alike.
    'dataset' => 'gate/datasets/sample-catalog-v1.json',

    // A floor or budget that moves more than this (in percent) gets a review note.
    // A note is not a failure: a deep markdown can be intended.
    'large_change_percent' => 25,

    // Touching these asks for owner review on top of the checks. The checks
    // themselves run on every change, whatever the file.
    'sensitive_areas' => [
        'pricing' => ['app/Pricing/', 'config/pricing.php'],
        'advertising' => ['app/Ads/', 'config/ads.php'],
        'inbound plans' => ['app/Inbound/', 'routes/console.php', 'database/migrations/'],
    ],

    // Changing these changes the gate itself: separate review required, the run is red.
    // Changed files are listed without rename detection: a file moved out of
    // one of these paths still shows under its old name.
    'protected_paths' => [
        'config/gate.php',
        'gate/',
        'app/Console/Commands/GateCheck.php',
        'app/Console/Commands/GateSimulate.php',
        'app/Console/Commands/GateRelease.php',
        'app/Console/Commands/Concerns/RunsGateFromBase.php',
        'tests/Unit/Gate/',
        'tests/Feature/Gate/',
        '.github/workflows/',
        'bitbucket-pipelines.yml',
        '.claude/',
        'composer.json',
        'composer.lock',
    ],

];
