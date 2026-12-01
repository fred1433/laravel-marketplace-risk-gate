<?php

namespace App\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Turns the replenishment needs of a business day into inbound operations.
 * Each need gives exactly one operation: the key is derived from the need,
 * not from the clock, so a second run of the same day creates nothing.
 */
final class InboundOperationPlanner
{
    public function createForDate(string $businessDate): int
    {
        $needs = DB::table('replenishment_needs')
            ->where('business_date', $businessDate)
            ->orderBy('id')
            ->get();

        $created = 0;

        foreach ($needs as $need) {
            $created += DB::table('inbound_operations')->insertOrIgnore([
                'operation_key' => 'need-'.$need->id,
                'need_id' => $need->id,
                'sku' => $need->sku,
                'quantity' => $need->quantity,
                'status' => InboundStatus::PENDING,
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $created;
    }
}
