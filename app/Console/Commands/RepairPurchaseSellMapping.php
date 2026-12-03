<?php

namespace App\Console\Commands;

use App\Business;
use Carbon\Carbon;
use DB;
use Illuminate\Console\Command;

/**
 * Repairs purchase lines whose sell mapping (transaction_sell_lines_purchase_lines)
 * and quantity_sold drifted apart, e.g. due to the old mapDecrementPurchaseQuantity bug
 * that released too much quantity when a sell line quantity was reduced.
 *
 * For each affected variation & location:
 *  1. Sell mappings exceeding a purchase line's capacity are moved to purchase lines
 *     that still have free quantity (FIFO/LIFO as per business accounting method).
 *  2. quantity_sold of every purchase line is set to its mapped (net of returns) quantity.
 *
 * Only touches affected variations. Runs as a dry run unless --apply is given.
 */
class RepairPurchaseSellMapping extends Command
{
    protected $signature = 'pos:repairPurchaseSellMapping
                            {--business= : Only repair this business id}
                            {--variation= : Only repair this variation id}
                            {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Repair purchase lines whose quantity_sold does not match their sell mapping (dry run unless --apply)';

    protected $lot_types = ['purchase', 'purchase_transfer', 'opening_stock', 'production_purchase'];

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY mode: changes will be written.' : 'DRY RUN: no changes will be written (use --apply to write).');

        $businesses = Business::query();
        if (! empty($this->option('business'))) {
            $businesses->where('id', $this->option('business'));
        }

        $total_repaired = 0;
        $total_skipped = 0;

        foreach ($businesses->get() as $business) {
            $groups = $this->affectedGroups($business->id);
            if (empty($groups)) {
                continue;
            }

            $this->line('');
            $this->info("Business #{$business->id} {$business->name}: ".count($groups).' affected variation/location(s)');

            $rows = [];
            $skipped = [];
            foreach ($groups as $group) {
                $name = $this->variationName($group->variation_id);
                DB::beginTransaction();
                try {
                    $result = $this->repairGroup($business, $group->variation_id, $group->location_id);
                    if ($apply && empty($result['skip'])) {
                        DB::commit();
                    } else {
                        DB::rollBack();
                    }
                } catch (\Exception $e) {
                    DB::rollBack();
                    $result = ['skip' => 'error: '.$e->getMessage()];
                }

                if (! empty($result['skip'])) {
                    $total_skipped++;
                    $skipped[] = [$group->variation_id, $name, $group->location_id, $result['skip']];

                    continue;
                }

                $total_repaired++;
                $rows[] = [
                    $group->variation_id,
                    $name,
                    $group->location_id,
                    $this->n($result['stock']),
                    $this->n($result['before_remaining']),
                    $this->n($result['after_remaining']),
                    $this->n($result['before_value']),
                    $this->n($result['after_value']),
                    $this->n($result['moved']),
                    $result['synced_returns'],
                ];
            }

            if (! empty($rows)) {
                $this->table(
                    ['Variation', 'Product', 'Location', 'Stock', 'Lots left before', 'Lots left after', 'Value before', 'Value after', 'Qty re-mapped', 'Returns synced'],
                    $rows
                );
            }
            if (! empty($skipped)) {
                $this->warn('Skipped, needs manual review:');
                $this->table(['Variation', 'Product', 'Location', 'Reason'], $skipped);
            }
        }

        $this->line('');
        $this->info(($apply ? 'Repaired' : 'Would repair')." {$total_repaired} variation/location(s), skipped {$total_skipped}.");

        return 0;
    }

    protected function variationName($variation_id)
    {
        $variation = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('v.id', $variation_id)
            ->select('p.name', 'v.name as variation', 'v.sub_sku')
            ->first();
        if (empty($variation)) {
            return '';
        }

        $name = $variation->name;
        if ($variation->variation != 'DUMMY') {
            $name .= ' - '.$variation->variation;
        }
        if (! empty($variation->sub_sku)) {
            $name .= ' ('.$variation->sub_sku.')';
        }

        return $name;
    }

    /**
     * Variation/location pairs having at least one purchase line whose sell mapping
     * does not match quantity_sold or exceeds the purchase line capacity.
     */
    protected function affectedGroups($business_id)
    {
        $query = DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->leftJoin(DB::raw('(SELECT purchase_line_id, SUM(quantity - qty_returned) AS mapped
                    FROM transaction_sell_lines_purchase_lines WHERE sell_line_id IS NOT NULL
                    GROUP BY purchase_line_id) AS m'), 'm.purchase_line_id', '=', 'pl.id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', $this->lot_types)
            ->where('t.status', 'received')
            ->whereRaw('(ABS(COALESCE(m.mapped, 0) - pl.quantity_sold) > 0.0001
                OR COALESCE(m.mapped, 0) > pl.quantity - pl.quantity_adjusted - pl.quantity_returned - pl.mfg_quantity_used + 0.0001)')
            ->select('pl.variation_id', 't.location_id')
            ->distinct();

        if (! empty($this->option('variation'))) {
            $query->where('pl.variation_id', $this->option('variation'));
        }

        return $query->get()->all();
    }

    protected function repairGroup($business, $variation_id, $location_id)
    {
        $order = $business->accounting_method == 'lifo' ? 'desc' : 'asc';

        $lots = DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.business_id', $business->id)
            ->where('t.location_id', $location_id)
            ->whereIn('t.type', $this->lot_types)
            ->where('t.status', 'received')
            ->where('pl.variation_id', $variation_id)
            ->orderBy('t.transaction_date', $order)
            ->orderBy('pl.id', $order)
            ->select('pl.id', 'pl.quantity', 'pl.quantity_sold', 'pl.quantity_adjusted', 'pl.quantity_returned', 'pl.mfg_quantity_used', 'pl.purchase_price_inc_tax')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lot_ids = $lots->keys()->all();

        //Cases this command can not repair safely, reported for manual review
        if ($lots->contains(function ($lot) {
            return $lot->quantity <= 0;
        })) {
            return ['skip' => 'purchase/opening stock line with zero or negative quantity'];
        }

        $negative_sell_lines = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business->id)
            ->where('t.location_id', $location_id)
            ->where('tsl.variation_id', $variation_id)
            ->where('tsl.quantity', '<', 0)
            ->count();

        //Sync mapping qty_returned with the sell line quantity_returned (quantity_sold already reflects returns)
        $sell_lines = DB::table('transaction_sell_lines as tsl')
            ->whereIn('tsl.id', function ($q) use ($lot_ids) {
                $q->select('sell_line_id')->from('transaction_sell_lines_purchase_lines')
                    ->whereIn('purchase_line_id', $lot_ids)->whereNotNull('sell_line_id');
            })
            ->select('tsl.id', 'tsl.quantity', 'tsl.quantity_returned')
            ->get();

        $synced_returns = 0;
        foreach ($sell_lines as $sell_line) {
            $map_rows = DB::table('transaction_sell_lines_purchase_lines')
                ->where('sell_line_id', $sell_line->id)
                ->orderBy('id', 'asc')
                ->get();

            if (abs($map_rows->sum('quantity') - $sell_line->quantity) > 0.0001) {
                return ['skip' => "sell line {$sell_line->id} quantity {$sell_line->quantity} but mapped ".$map_rows->sum('quantity')];
            }

            if (abs($map_rows->sum('qty_returned') - $sell_line->quantity_returned) <= 0.0001) {
                continue;
            }

            //Same order as TransactionUtil::updateQuantitySoldFromSellLine
            $returned_left = $sell_line->quantity_returned;
            foreach ($map_rows as $map_row) {
                $qty_returned = min($map_row->quantity, max($returned_left, 0));
                $returned_left -= $qty_returned;
                if (abs($qty_returned - $map_row->qty_returned) > 0.0001) {
                    DB::table('transaction_sell_lines_purchase_lines')->where('id', $map_row->id)
                        ->update(['qty_returned' => $qty_returned, 'updated_at' => Carbon::now()]);
                }
            }
            $synced_returns++;
        }

        $mapped = DB::table('transaction_sell_lines_purchase_lines')
            ->whereIn('purchase_line_id', $lot_ids)
            ->whereNotNull('sell_line_id')
            ->groupBy('purchase_line_id')
            ->select('purchase_line_id', DB::raw('SUM(quantity - qty_returned) AS mapped'))
            ->pluck('mapped', 'purchase_line_id');

        $capacity = [];
        $map_qty = [];
        $before_remaining = 0;
        $before_value = 0;
        foreach ($lots as $id => $lot) {
            $capacity[$id] = $lot->quantity - $lot->quantity_adjusted - $lot->quantity_returned - $lot->mfg_quantity_used;
            $map_qty[$id] = (float) ($mapped[$id] ?? 0);
            $left = $capacity[$id] - $lot->quantity_sold;
            $before_remaining += $left;
            $before_value += $left * $lot->purchase_price_inc_tax;
        }

        $now = Carbon::now();
        $moved = 0;
        $unresolved = 0;

        foreach ($lots as $id => $lot) {
            $excess = $map_qty[$id] - $capacity[$id];
            if ($excess <= 0.0001) {
                continue;
            }

            //Latest mappings are the ones that consumed non-existent quantity
            $map_rows = DB::table('transaction_sell_lines_purchase_lines')
                ->where('purchase_line_id', $id)
                ->whereNotNull('sell_line_id')
                ->whereRaw('quantity > qty_returned')
                ->orderBy('id', 'desc')
                ->get();

            foreach ($map_rows as $map_row) {
                if ($excess <= 0.0001) {
                    break;
                }

                $take = min($excess, $map_row->quantity - $map_row->qty_returned);

                //Allocate to purchase lines that still have free quantity
                $allocations = [];
                $to_allocate = $take;
                foreach ($lots as $target_id => $target) {
                    if ($to_allocate <= 0.0001) {
                        break;
                    }
                    $free = $capacity[$target_id] - $map_qty[$target_id];
                    if ($target_id == $id || $free <= 0.0001) {
                        continue;
                    }
                    $qty = min($free, $to_allocate);
                    $allocations[$target_id] = $qty;
                    $map_qty[$target_id] += $qty;
                    $to_allocate -= $qty;
                }

                $allocated = $take - $to_allocate;
                if ($allocated <= 0.0001) {
                    continue;
                }

                $new_quantity = $map_row->quantity - $allocated;
                if ($new_quantity <= 0.0001 && $map_row->qty_returned == 0) {
                    DB::table('transaction_sell_lines_purchase_lines')->where('id', $map_row->id)->delete();
                } else {
                    DB::table('transaction_sell_lines_purchase_lines')->where('id', $map_row->id)
                        ->update(['quantity' => $new_quantity, 'updated_at' => $now]);
                }

                foreach ($allocations as $target_id => $qty) {
                    DB::table('transaction_sell_lines_purchase_lines')->insert([
                        'sell_line_id' => $map_row->sell_line_id,
                        'purchase_line_id' => $target_id,
                        'quantity' => $qty,
                        'qty_returned' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $map_qty[$id] -= $allocated;
                $excess -= $allocated;
                $moved += $allocated;
            }

            if ($excess > 0.0001) {
                $unresolved += $excess;
            }
        }

        if ($unresolved > 0.0001) {
            return ['skip' => "oversold: {$this->n($unresolved)} sold with no purchase quantity to map to"];
        }

        //quantity_sold must equal the mapped quantity (net of sell returns)
        $after_remaining = 0;
        $after_value = 0;
        foreach ($lots as $id => $lot) {
            if (abs($lot->quantity_sold - $map_qty[$id]) > 0.0001) {
                DB::table('purchase_lines')->where('id', $id)
                    ->update(['quantity_sold' => $map_qty[$id], 'updated_at' => $now]);
            }
            $left = $capacity[$id] - $map_qty[$id];
            $after_remaining += $left;
            $after_value += $left * $lot->purchase_price_inc_tax;
        }

        $stock = DB::table('variation_location_details')
            ->where('variation_id', $variation_id)
            ->where('location_id', $location_id)
            ->value('qty_available');

        //Safety net: never leave purchase lines further away from the actual stock than before
        if (abs($after_remaining - $stock) > abs($before_remaining - $stock) + 0.0001) {
            $reason = 'repair would move purchase lines further from stock ('.$this->n($before_remaining).' -> '.$this->n($after_remaining).', stock '.$this->n($stock).')';
            if ($negative_sell_lines > 0) {
                $reason .= "; has {$negative_sell_lines} sell line(s) with negative quantity";
            }

            return ['skip' => $reason];
        }

        return compact('stock', 'before_remaining', 'after_remaining', 'before_value', 'after_value', 'moved', 'synced_returns');
    }

    protected function n($value)
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }
}
