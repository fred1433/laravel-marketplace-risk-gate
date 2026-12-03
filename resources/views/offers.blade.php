<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sample offers</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #1b2230; }
        table { border-collapse: collapse; font-variant-numeric: tabular-nums; }
        th, td { padding: .35rem .8rem; border-bottom: 1px solid #ddd; text-align: left; }
        td.num, th.num { text-align: right; }
    </style>
</head>
<body>
    <h1>Sample offers</h1>
    <p>Fictional catalog used by the risk gate. Amounts in USD.</p>
    <table>
        <thead>
            <tr>
                <th>SKU</th>
                <th>Style</th>
                <th>Marketplace</th>
                <th class="num">List price</th>
                <th class="num">Repricer floor</th>
                <th class="num">Minimum price</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($offers as $offer)
                <tr>
                    <td>{{ $offer->sku }}</td>
                    <td>{{ $offer->style }}, {{ $offer->color }}, {{ $offer->size }}</td>
                    <td>{{ $offer->marketplace }}</td>
                    <td class="num">{{ number_format($offer->listPriceCents / 100, 2) }}</td>
                    <td class="num">{{ number_format($floors->floorFor($offer) / 100, 2) }}</td>
                    <td class="num">{{ number_format($offer->minimumPriceCents / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
