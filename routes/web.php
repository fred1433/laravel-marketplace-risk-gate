<?php

use App\Pricing\FloorPriceCalculator;
use App\Pricing\Offer;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/offers'));

// Read-only list of the fictional catalog with the floor each offer would get.
Route::get('/offers', function () {
    $data = json_decode((string) file_get_contents(base_path('gate/datasets/sample-catalog-v1.json')), true, 512, JSON_THROW_ON_ERROR);
    $floors = FloorPriceCalculator::fromConfig();

    return view('offers', [
        'offers' => array_map(fn (array $row) => Offer::fromArray($row, $data['currency']), $data['offers']),
        'floors' => $floors,
    ]);
});
