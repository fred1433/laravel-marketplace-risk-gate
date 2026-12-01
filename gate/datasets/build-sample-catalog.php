<?php

/*
 * Builds gate/datasets/sample-catalog-v1.json, the fictional catalog every gate
 * run uses. Deterministic: running it again gives the same bytes.
 *
 *   php gate/datasets/build-sample-catalog.php > gate/datasets/sample-catalog-v1.json
 *
 * Changing the dataset changes its sha256, which the release check compares:
 * a dataset change needs its own review.
 */

$seed = 20261201;
$next = function (int $min, int $max) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) % 2147483648;

    return $min + $seed % ($max - $min + 1);
};
$percentOf = fn (int $cents, int $percent): int => intdiv($cents * $percent + 50, 100);

// style, code, season, list price in cents (size M), two colors
$styles = [
    ['Chore jacket', 'CJK', 'FW25', 8900, [['Navy', 'NVY'], ['Olive', 'OLV']]],
    ['Merino cardigan', 'MCD', 'FW25', 7400, [['Oat', 'OAT'], ['Charcoal', 'CHR']]],
    ['Corduroy trouser', 'CRT', 'FW25', 6200, [['Rust', 'RST'], ['Black', 'BLK']]],
    ['Fleece half-zip', 'FHZ', 'FW25', 5600, [['Stone', 'STN'], ['Forest', 'FRS']]],
    ['Linen camp shirt', 'LCS', 'SS26', 4800, [['White', 'WHT'], ['Sky', 'SKY']]],
    ['Rib crew tee', 'RCT', 'SS26', 2400, [['Oat', 'OAT'], ['Black', 'BLK']]],
    ['Pleated chino', 'PCH', 'SS26', 5400, [['Khaki', 'KHK'], ['Navy', 'NVY']]],
    ['Denim overshirt', 'DOS', 'FW26', 6800, [['Indigo', 'IND'], ['Ecru', 'ECR']]],
    ['Quilted vest', 'QVT', 'FW26', 7800, [['Black', 'BLK'], ['Olive', 'OLV']]],
    ['Wool beanie', 'WBN', 'FW26', 2200, [['Rust', 'RST'], ['Grey', 'GRY']]],
];
$sizes = [['S', -400], ['M', 0], ['L', 0], ['XL', 400], ['XXL', 800]];
$marketplaces = ['Amazon US', 'Walmart US'];

$offers = [];
foreach ($styles as [$style, $code, $season, $list, $colors]) {
    foreach ($colors as $c => [$color, $colorCode]) {
        foreach ($sizes as $s => [$size, $delta]) {
            $listPrice = $list + $delta;
            $offers[] = [
                'sku' => sprintf('HR-%s-%s-%s', $code, $colorCode, $size),
                'style' => $style,
                'color' => $color,
                'size' => $size,
                'marketplace' => $marketplaces[($c + $s) % 2],
                'season' => $season,
                'list_price_cents' => $listPrice,
                // Demo minimum: between 50 % and 66 % of list. Not anyone's real rule.
                'minimum_price_cents' => $percentOf($listPrice, $next(50, 66)),
            ];
        }
    }
}

$campaigns = [];
$i = 0;
foreach ($styles as [$style]) {
    foreach (['exact match', 'broad match'] as $match) {
        if (count($campaigns) >= 24) {
            break;
        }
        $budget = $next(5, 30) * 500;
        $campaigns[] = [
            'id' => sprintf('CMP-%03d', ++$i),
            'name' => "{$style}, {$match}",
            'marketplace' => $marketplaces[$i % 2],
            'daily_budget_cents' => $budget,
            // Demo cap: 150 % of the usual daily budget.
            'daily_cap_cents' => $percentOf($budget, 150),
        ];
    }
}
foreach (['Brand defense', 'Category, outerwear', 'Category, knitwear', 'Retargeting'] as $name) {
    $budget = $next(5, 30) * 500;
    $campaigns[] = [
        'id' => sprintf('CMP-%03d', ++$i),
        'name' => $name,
        'marketplace' => $marketplaces[$i % 2],
        'daily_budget_cents' => $budget,
        'daily_cap_cents' => $percentOf($budget, 150),
    ];
}

$dataset = [
    'id' => 'sample-catalog-v1',
    'fictional' => true,
    'brand' => 'Hollis Row (fictional)',
    'currency' => 'USD',
    'note' => 'Invented catalog for the risk gate demo. No real brand, price, campaign or marketplace data.',
    'offers' => $offers,
    'campaigns' => $campaigns,
    'inbound_needs' => [
        ['id' => 1, 'sku' => 'HR-CJK-NVY-M', 'quantity' => 48, 'business_date' => '2026-11-01'],
        ['id' => 2, 'sku' => 'HR-CJK-NVY-M', 'quantity' => 24, 'business_date' => '2026-11-01'],
        ['id' => 3, 'sku' => 'HR-RCT-OAT-L', 'quantity' => 96, 'business_date' => '2026-11-01'],
    ],
];

echo json_encode($dataset, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
