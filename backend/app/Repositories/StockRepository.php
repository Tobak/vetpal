<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Materials: stock movements, alerts and the controlled-drugs register. */
class StockRepository
{
    /** Add $delta (negative: take) to a product's stock, never below 0. */
    public function adjustProduct(string $productId, int $delta): void
    {
        DB::update('UPDATE products SET stock = GREATEST(stock + ?, 0) WHERE user_id = ? AND product_id = ?', [$delta, Tenant::id(), $productId]);
    }

    /** Add $delta to what is left of a batch, never below 0. */
    public function adjustBatch(string $batchId, int $delta): void
    {
        DB::update('UPDATE stock_batches SET quantity = GREATEST(COALESCE(quantity, 0) + ?, 0) WHERE user_id = ? AND batch_id = ?', [$delta, Tenant::id(), $batchId]);
    }

    public function setBatchQuantity(string $batchId, int $quantity): void
    {
        Tenant::table('stock_batches')->where('batch_id', $batchId)->update(['quantity' => $quantity]);
    }

    /** A visit's date (Y-m-d), or null. */
    public function visitDate(string $recordId): ?string
    {
        return Tenant::table('clinical_history')->where('record_id', $recordId)->value('visit_date');
    }

    /**
     * Products at or below their minimum stock (those with a minimum), the
     * emptiest first.
     *
     * @return array<int, object>
     */
    public function lowStock(): array
    {
        return Tenant::table('products')
            ->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')
            ->orderByRaw('stock - min_stock')->orderBy('name')
            ->select('product_id', 'name', 'category', 'unit', 'stock', 'min_stock')
            ->get()->all();
    }

    /**
     * Batches with stock left that expire by $until (already expired ones too),
     * soonest first.
     *
     * @return array<int, object>
     */
    public function expiringBy(string $until): array
    {
        return Tenant::table('stock_batches as b')
            ->join('products as p', fn ($j) => Tenant::on($j, 'p.product_id', 'b.product_id'))
            ->whereNotNull('b.expiry_date')->where('b.expiry_date', '<=', $until)->where('b.quantity', '>', 0)
            ->orderBy('b.expiry_date')->orderBy('p.name')
            ->select('b.batch_id', 'b.lot_number', 'b.expiry_date', 'b.quantity', 'p.product_id', 'p.name', 'p.unit')
            ->get()->all();
    }

    /**
     * Batches of $category received between two dates (inclusive), with their product.
     *
     * @return array<int, object>
     */
    public function receivedBetween(string $category, string $from, string $to): array
    {
        return Tenant::table('stock_batches as b')
            ->join('products as p', fn ($j) => Tenant::on($j, 'p.product_id', 'b.product_id'))
            ->where('p.category', $category)->whereBetween('b.received_date', [$from, $to])
            ->select('b.batch_id', 'b.received_date as date', 'b.lot_number', 'b.received_quantity as quantity', 'b.notes',
                'p.product_id', 'p.name as product', 'p.unit')
            ->get()->all();
    }

    /**
     * Uses of $category in visits between two dates (inclusive), with the
     * product, lot, patient and owner.
     *
     * @return array<int, object>
     */
    public function usedBetween(string $category, string $from, string $to): array
    {
        return Tenant::table('stock_usage as u')
            ->join('products as p', fn ($j) => Tenant::on($j, 'p.product_id', 'u.product_id'))
            ->join('clinical_history as h', fn ($j) => Tenant::on($j, 'h.record_id', 'u.record_id'))
            // The pet and its owner are **left** joined: a controlled drug given to an
            // animal is a line of a register the clinic answers for by law, and deleting
            // the pet afterwards must not take it out of the register. The visit keeps
            // the pet's name when that happens (the Registry's 'keeps_name'), which is
            // what the line then says — with no code to link to.
            ->leftJoin('patients as pt', fn ($j) => Tenant::on($j, 'pt.patient_id', 'h.patient_id'))
            ->leftJoin('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'pt.owner_id'))
            ->leftJoin('stock_batches as b', fn ($j) => Tenant::on($j, 'b.batch_id', 'u.batch_id'))
            ->where('p.category', $category)->whereBetween('h.visit_date', [$from, $to])
            ->select('u.usage_id', 'h.visit_date as date', 'b.lot_number', 'u.quantity', 'u.notes', 'u.record_id',
                'p.product_id', 'p.name as product', 'p.unit', 'pt.patient_id', 'o.name as owner')
            ->selectRaw('COALESCE(pt.name, h.patient_name) as patient')
            ->get()->all();
    }

    /**
     * The material whose pack carries this barcode, in any of the forms it may
     * have been stored in (App\Support\Gs1::forms), or null.
     *
     * @param  list<string>  $forms
     */
    public function productByGtin(array $forms): ?object
    {
        return Tenant::table('products')->whereIn('gtin', $forms)
            ->select('product_id', 'name', 'unit')->first();
    }

    /** A material's batch with this lot number, the one going off last where there are several, or null. */
    public function batchByLot(string $productId, string $lot): ?object
    {
        return Tenant::table('stock_batches')->where('product_id', $productId)->where('lot_number', $lot)
            ->orderByDesc('expiry_date')->orderByDesc('batch_id')
            ->select('batch_id', 'lot_number', 'expiry_date', 'quantity')->first();
    }

    /**
     * Batches of any material with exactly this lot number, with the material's
     * name, the one going off last first — a scanned pack whose barcode no
     * material carries may still be a delivery the clinic has typed in by hand.
     *
     * @return array<int, object>
     */
    public function batchesWithLot(string $lot, int $limit): array
    {
        return Tenant::table('stock_batches as b')
            ->join('products as p', fn ($j) => Tenant::on($j, 'p.product_id', 'b.product_id'))
            ->where('b.lot_number', $lot)
            ->orderByDesc('b.expiry_date')->orderByDesc('b.batch_id')->limit($limit)
            ->select('b.batch_id', 'b.lot_number', 'p.product_id', 'p.name')
            ->get()->all();
    }

    /**
     * Products of $category with their current stock, by name.
     *
     * @return array<int, object>
     */
    public function productsIn(string $category): array
    {
        return Tenant::table('products')->where('category', $category)->orderBy('name')
            ->select('product_id', 'name', 'unit', 'stock')->get()->all();
    }
}
