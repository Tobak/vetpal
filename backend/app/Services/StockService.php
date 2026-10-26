<?php

namespace App\Services;

use App\Repositories\RecordRepository;
use App\Repositories\StockRepository;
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

    /** A use's lot must not have expired by the visit's date (the table validator of 'stock_usage'). */
    public function rowErrors(array $data): array
    {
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

    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d && $d->format('Y-m-d') === $value ? $d : null;
    }
}
