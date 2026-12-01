<?php

use App\Gate\SampleDataset;
use App\Pricing\FloorPriceCalculator;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/offers'));

// Read-only list of the fictional catalog with the floor each offer would get.
Route::get('/offers', function () {
    $dataset = SampleDataset::load(SampleDataset::defaultPath());
    $floors = FloorPriceCalculator::fromConfig();

    return view('offers', [
        'offers' => $dataset->offers,
        'floors' => $floors,
    ]);
});
