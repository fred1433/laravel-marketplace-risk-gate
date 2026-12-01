<?php

// Sample pricing settings for the demo catalog. Fictional values.

return [

    // Floor price sent to the repricing software, as a percent of list price.
    'floor_percent_of_list' => 80,

    // Seasonal adjustment of that floor, in percent (100 = no change).
    'season_floor_percent' => [
        'FW25' => 100,
        'SS26' => 100,
        'FW26' => 100,
    ],

];
