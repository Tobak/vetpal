<?php

namespace App\Services;

use App\Repositories\RecordRepository;
use App\Repositories\StockRepository;
use App\Support\Gs1;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Materials management. A product's stock is edited by hand (a count) and
 * moved by its batches and uses:
 *   - a new batch adds what is left of it (all it received, unless given);
 *     changing that quantity moves the stock by the difference, deleting the
 *     batch (discarded) takes what was left;
 *   - a use in a visit takes its quantity from the product and its lot;
 *     changing it moves by the difference, deleting it gives it back.
 * Stock never goes below 0. A deleted visit or product takes its uses with
 * it (database cascade) without giving anything back: it was used.
 * Also the dashboard's alerts and the controlled-drugs register.
 */
class StockService
{
    public const MAX_QUANTITY = 999999;

    /** Batches expiring within this many days of the dashboard date are listed. */
    public const EXPIRY_DAYS = 60;

    public function __construct(private StockRepository $stock, private RecordRepository $records) {}

    /**
     * The table validator of two tables: a material's barcode must be a GTIN
     * and no other material's, and one offered in the portal must be sold
     * without a prescription and have a price ('products' — the one with a
     * `gtin` and a `category`); a use's lot must not have expired by the
     * visit's date ('stock_usage').
     */
    public function rowErrors(array $data): array
    {
        if (array_key_exists('category', $data) || array_key_exists('gtin', $data)) {
            return [...$this->saleErrors($data), ...$this->gtinErrors($data)];
        }
        $batch = isset($data['batch_id']) ? $this->records->find('stock_batches', (string) $data['batch_id']) : null;
        if (! $batch || ! $batch['expiry_date']) {
            return [];
        }
        $on = $this->stock->visitDate((string) ($data['record_id'] ?? '')) ?? now()->format('Y-m-d');
        if ($batch['expiry_date'] < $on) {
            return [__('Lot :lot expired on :date.', ['lot' => $batch['lot_number'], 'date' => $batch['expiry_date']])];
        }

        return [];
    }

    /**
     * The categories an owner may order from the portal
     * (App\Services\ProductOrderService). Everything else — a medicine, a
     * vaccine, a controlled drug — is supplied on a prescription, and a basket
     * is not one; an antimicrobial is refused whatever its category.
     */
    public const SOLD_IN_PORTAL = ['food', 'consumable', 'other'];

    /**
     * A material offered in the portal: one an owner may buy without a
     * prescription, and one with a price to show them.
     *
     * @param  array<string, mixed>  $data
     * @return string[]
     */
    private function saleErrors(array $data): array
    {
        if (($data['portal'] ?? 'no') !== 'yes') {
            return [];
        }
        if (! in_array($data['category'] ?? null, self::SOLD_IN_PORTAL, true) || ($data['antimicrobial'] ?? 'no') === 'yes') {
            return [__('Only food, consumables and other materials can be ordered from the portal: medicines are supplied on a prescription.')];
        }
        if (($data['price'] ?? null) === null || $data['price'] === '') {
            return [__('Give it a selling price before owners can order it.')];
        }

        return [];
    }

    /**
     * A material's barcode must be a GTIN and no other material's.
     *
     * @param  array<string, mixed>  $data
     * @return string[]
     */
    private function gtinErrors(array $data): array
    {
        $gtin = (string) ($data['gtin'] ?? '');
        if ($gtin === '') {
            return [];
        }
        if (! Gs1::validGtin($gtin)) {
            return [__('The barcode must be the 8, 12, 13 or 14 digits under the bars, with its last digit right.')];
        }
        // In any of its forms: the unique key sees «5012345678900» and
        // «05012345678900» as two values, and they are one pack.
        $other = $this->stock->productByGtin(Gs1::forms($gtin));

        return $other && $other->product_id !== ($data['product_id'] ?? null)
            ? [__('«:name» already has this barcode.', ['name' => $other->name])] : [];
    }

    /** A batch or use was saved: move the stock; $before is the stored row before an update ([] when new). */
    public function saved(string $table, string $id, array $before): void
    {
        $row = $this->records->find($table, $id);
        if (! $row) {
            return;
        }
        if ($table === 'stock_batches') {
            if ($row['quantity'] === null) { // empty: all of it is in stock
                $row['quantity'] = (int) $row['received_quantity'];
                $this->stock->setBatchQuantity($id, $row['quantity']);
            }
            if ($before) {
                $this->stock->adjustProduct($before['product_id'], -(int) $before['quantity']);
            }
            $this->stock->adjustProduct($row['product_id'], (int) $row['quantity']);
        } elseif ($table === 'stock_usage') {
            if ($before) {
                $this->giveBack($before);
            }
            $this->stock->adjustProduct($row['product_id'], -(int) $row['quantity']);
            if ($row['batch_id'] !== null) {
                $this->stock->adjustBatch($row['batch_id'], -(int) $row['quantity']);
            }
        }
    }

    /** A batch or use was deleted ($row: the deleted row). */
    public function deleted(string $table, array $row): void
    {
        if ($table === 'stock_batches') {
            $this->stock->adjustProduct($row['product_id'], -(int) $row['quantity']);
        } elseif ($table === 'stock_usage') {
            $this->giveBack($row);
        }
    }

    private function giveBack(array $usage): void
    {
        $this->stock->adjustProduct($usage['product_id'], (int) $usage['quantity']);
        if ($usage['batch_id'] !== null) {
            $this->stock->adjustBatch($usage['batch_id'], (int) $usage['quantity']);
        }
    }

    /**
     * The dashboard's warnings on $date: products at or below their minimum,
     * and batches with stock left that have expired or expire within EXPIRY_DAYS
     * (days_left < 0: expired).
     *
     * @return array{low: array, expiring: array}
     */
    public function alerts(CarbonImmutable $date): array
    {
        $expiring = array_map(fn (object $b) => (array) $b + [
            'days_left' => (int) $date->diffInDays(CarbonImmutable::parse($b->expiry_date), false),
        ], $this->stock->expiringBy($date->addDays(self::EXPIRY_DAYS)->format('Y-m-d')));

        return ['low' => array_map(fn (object $p) => (array) $p, $this->stock->lowStock()), 'expiring' => $expiring];
    }

    /**
     * The controlled-drugs register between two dates (Y-m-d, inclusive; this
     * month by default): every batch received and every use in a visit, by
     * date, and each controlled product's current stock.
     *
     * @return array{from: string, to: string, entries: array, products: array}
     */
    public function register(string $from = '', string $to = ''): array
    {
        $from = self::date($from) ?? new DateTimeImmutable('first day of this month');
        $to = self::date($to) ?? new DateTimeImmutable('last day of this month');
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        [$f, $t] = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        $entries = [
            ...array_map(fn (object $r) => ['type' => 'received'] + (array) $r, $this->stock->receivedBetween('controlled', $f, $t)),
            ...array_map(fn (object $r) => ['type' => 'used'] + (array) $r, $this->stock->usedBetween('controlled', $f, $t)),
        ];
        usort($entries, fn ($a, $b) => [$a['date'], $a['product'], $a['type']] <=> [$b['date'], $b['product'], $b['type']]);

        return [
            'from' => $f, 'to' => $t, 'entries' => $entries,
            'products' => array_map(fn (object $p) => (array) $p, $this->stock->productsIn('controlled')),
        ];
    }

    /**
     * What a scanned pack is (App\Support\Gs1): its barcode, lot, expiry and
     * serial, the material carrying that barcode in this clinic, and — where
     * the code has a lot — that material's batch of it. Null when the code is
     * not a pack's at all.
     *
     * @return array{gtin: string, lot: ?string, expiry: ?string, serial: ?string, product: ?array, batch: ?array}|null
     */
    public function scan(string $code): ?array
    {
        $pack = Gs1::parse($code);
        if ($pack === null) {
            return null;
        }
        $product = $this->stock->productByGtin(Gs1::forms($pack['gtin']));
        $batch = $product && $pack['lot'] !== null ? $this->stock->batchByLot($product->product_id, $pack['lot']) : null;

        return $pack + ['product' => $product ? (array) $product : null, 'batch' => $batch ? (array) $batch : null];
    }

    /**
     * The clinic's batches with exactly this lot number, whatever material they
     * are of: what a scanned pack names when its barcode is on no material.
     *
     * @return list<array{batch_id: string, lot_number: string, product_id: string, name: string}>
     */
    public function batchesWithLot(string $lot, int $limit): array
    {
        return array_values(array_map(fn (object $b) => [
            'batch_id' => (string) $b->batch_id, 'lot_number' => (string) $b->lot_number,
            'product_id' => (string) $b->product_id, 'name' => (string) $b->name,
        ], $this->stock->batchesWithLot($lot, $limit)));
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d && $d->format('Y-m-d') === $value ? $d : null;
    }
}
