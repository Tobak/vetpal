<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Repositories\ProductOrderRepository;
use App\Repositories\RecordRepository;
use App\Repositories\StockRepository;
use App\Support\PortalNews;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An owner ordering materials from the portal — food, a lead, shampoo — to
 * collect and **pay for at the clinic**; and the clinic answering.
 *
 * What is for sale is the clinic's own materials (`products`), the ones it
 * has marked as sold in the portal and priced: one count of stock, never a
 * second shop table to drift from it. Nothing a prescription is needed for is
 * ever offered (StockService::SOLD_IN_PORTAL, asked again on every read).
 *
 * An order is an **ask**, like an appointment request: writing one moves
 * nothing. It runs pending → ready (set aside, the owner told) → collected,
 * or ends declined or withdrawn. **Collected** is the one moment anything
 * moves: the stock comes off each material and the order becomes income in
 * the books, owed by the owner — or paid, when the clinic says how it was
 * paid as it hands it over. A declined or withdrawn order touched nothing.
 *
 * It is the owner's and not one animal's. Everything about who and which
 * clinic is taken from who the reader was worked out to be, never from the
 * body: the clinic is the (clinic, owner) pair, the owner its owner, and the
 * prices are read off the materials as they stand, so a request naming its
 * own price is a request naming nothing.
 *
 * The lines are copies — name, unit, price and VAT as they were when the
 * owner pressed the button — so the total they were shown is the total they
 * are asked for, whatever the price list says by the time they come in.
 */
class ProductOrderService
{
    /** Waiting orders one owner may have at one practice: the portal is not a way to fill a queue. */
    public const MAX_PENDING = 5;

    /** Different materials on one order. */
    public const MAX_LINES = 20;

    /** Of any one of them. A household's order, not a wholesaler's. */
    public const MAX_QUANTITY = 99;

    /** As long a message as the column holds. */
    public const MAX_MESSAGE = 255;

    /** How many of their own orders the portal hands over. */
    public const ROWS = 30;

    /** How it was paid, as it was handed over: the payments' own methods, less «written off». */
    public const METHODS = ['cash', 'card', 'bank', 'other'];

    public function __construct(
        private ProductOrderRepository $orders,
        private RecordRepository $records,
        private StockRepository $stock,
        private PortalPushService $push,
    ) {}

    /* ------------------------------------------------------- the owner's side */

    /**
     * The portal's page: what each of the reader's clinics sells, and their
     * own orders with what is on them.
     *
     * @return array{clinics: list<array{id: int, name: string}>, products: array<int, array<string, mixed>>, orders: array<int, array<string, mixed>>}
     */
    public function shop(PortalOwner $who): array
    {
        return [
            // Named, for the page's headings: codes are never shown to an owner.
            'clinics' => array_map(fn (array $c) => ['id' => $c['id'], 'name' => $c['name']], $who->clinics()),
            'products' => array_map(fn (object $p) => [
                'clinic_id' => (int) $p->user_id,
                'id' => (string) $p->product_id,
                'name' => (string) $p->name,
                'unit' => $p->unit === null ? null : (string) $p->unit,
                'category' => (string) $p->category,
                'price' => self::money((string) $p->price),
                'available' => (bool) $p->available,
            ], $this->orders->catalogue($who)),
            'orders' => $this->withLines($this->orders->forOwner($who, self::ROWS)),
        ];
    }

    /**
     * The owner ordering. Each line must be one of **that** clinic's
     * materials on sale now; the clinic comes from the pair, and the price
     * from the material.
     *
     * @param  array<string, mixed>  $input  lines: [{product_id, quantity}], message
     * @return array<string, mixed> the order as the portal reads it
     *
     * @throws RecordException 404 not their clinic, 422 nothing to order, an unknown material, too many waiting
     */
    public function place(PortalOwner $who, int $clinicId, array $input): array
    {
        $at = $who->at($clinicId);
        $ownerId = $who->ownerAt($clinicId) ?? throw RecordException::notFound();

        $wanted = $this->lines($input['lines'] ?? null);
        $products = $this->orders->saleable($clinicId, array_map('strval', array_keys($wanted)));
        if (count($products) !== count($wanted)) {
            throw new RecordException([__('Something on your order is no longer sold here. Please read the list again.')]);
        }
        if ($this->orders->countPending($at) >= self::MAX_PENDING) {
            throw new RecordException([__('You already have :count orders waiting at this clinic. Please wait for an answer before ordering again.',
                ['count' => self::MAX_PENDING])]);
        }

        $lines = [];
        $total = 0;
        foreach ($wanted as $id => $quantity) {
            $p = $products[$id];
            $price = self::cents((string) $p->price);
            $total += $price * $quantity;
            $lines[] = [
                'product_id' => (string) $id,
                'product_name' => (string) $p->name,
                'unit' => $p->unit === null ? null : (string) $p->unit,
                'quantity' => $quantity,
                'price' => self::fromCents($price),
                'vat_rate' => (int) $p->vat_rate,
            ];
        }
        if ($total > self::cents((string) LedgerService::MAX_AMOUNT)) {
            throw new RecordException([__('That order is too large to take in one go.')]);
        }
        $message = $this->message($input['message'] ?? '');

        $id = Tenant::act($clinicId, fn () => DB::transaction(function () use ($ownerId, $message, $total, $lines) {
            $id = $this->records->insertWithNewId('product_orders', [
                'owner_id' => $ownerId,
                'status' => 'pending',
                'message' => $message === '' ? null : $message,
                'total' => self::fromCents($total),
                'ordered_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
            ]);
            $this->orders->addLines($id, $lines);

            return $id;
        }));

        $row = $this->orders->findForOwner($at, $id) ?? throw RecordException::notFound();

        return $this->withLines([$row])[0];
    }

    /**
     * The owner taking one back while the clinic has not answered it.
     *
     * @throws RecordException 404 not theirs, 409 already answered
     */
    public function withdraw(PortalOwner $who, int $clinicId, string $id): void
    {
        $at = $who->at($clinicId);
        $row = $this->orders->findForOwner($at, $id) ?? throw RecordException::notFound();
        if ((string) $row->status !== 'pending'
            || ! $this->orders->withdraw($clinicId, $id, CarbonImmutable::now()->format('Y-m-d H:i:s'))) {
            throw new RecordException([__('The clinic has already answered this order.')], 409);
        }
    }

    /* ------------------------------------------------------ the clinic's side */

    /** How many the clinic has not answered: the menu's badge. */
    public function waiting(): int
    {
        return $this->orders->pendingCount();
    }

    /**
     * One order as its card reads it: the state, the owner and the lines.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404
     */
    public function show(string $id): array
    {
        $row = $this->orders->find($id) ?? throw RecordException::notFound();

        return $this->clinicRow($row);
    }

    /**
     * Set aside, waiting to be collected; the owner's device is told.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404, 409 not pending any more
     */
    public function ready(string $id): array
    {
        $row = $this->orders->find($id) ?? throw RecordException::notFound();
        if (! $this->orders->move($id, ['pending'], 'ready', ['ready_at' => self::now()])) {
            throw new RecordException([__('This order has already been answered.')], 409);
        }
        $this->push->aboutOrder((string) ($row->owner_id ?? ''), PortalNews::ORDER_READY, 'product_orders:'.$id);
        Acted::dispatch('order_ready', 'product_orders', $id, self::ownerName($row));

        return $this->show($id);
    }

    /**
     * Declined, waiting or set aside. Nothing had moved, so nothing moves back.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404, 409 already collected or ended
     */
    public function decline(string $id): array
    {
        $row = $this->orders->find($id) ?? throw RecordException::notFound();
        if (! $this->orders->move($id, ['pending', 'ready'], 'declined', ['answered_at' => self::now()])) {
            throw new RecordException([__('This order has already been answered.')], 409);
        }
        $this->push->aboutOrder((string) ($row->owner_id ?? ''), PortalNews::ORDER_DECLINED, 'product_orders:'.$id);
        Acted::dispatch('order_declined', 'product_orders', $id, self::ownerName($row));

        return $this->show($id);
    }

    /**
     * Handed over. The one moment anything moves, and all of it in one
     * transaction behind the conditional UPDATE, so it happens exactly once:
     * each material's stock comes down by what was on the order, and the
     * order becomes an income entry («Products sold»), owed by the owner —
     * or paid, with a payment by $method, when the clinic took the money as
     * it handed it over.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404, 409 already collected or ended
     */
    public function collect(string $id, ?string $method): array
    {
        $row = $this->orders->find($id) ?? throw RecordException::notFound();
        $method = in_array($method, self::METHODS, true) ? $method : null;
        $lines = $this->orders->lines($id);

        DB::transaction(function () use ($id, $row, $method, $lines) {
            $now = self::now();
            if (! $this->orders->move($id, ['pending', 'ready'], 'collected', ['answered_at' => $now])) {
                throw new RecordException([__('This order has already been answered.')], 409);
            }
            $vat = 0;
            foreach ($lines as $line) {
                if ($line->product_id !== null) {
                    $this->stock->adjustProduct((string) $line->product_id, -(int) $line->quantity);
                }
                $gross = self::cents((string) $line->price) * (int) $line->quantity;
                $rate = (int) $line->vat_rate;
                $vat += (int) round($gross * $rate / (100 + $rate));
            }
            $total = self::cents((string) $row->total);
            $today = substr($now, 0, 10);
            $entry = $this->records->insertWithNewId('ledger_entries', [
                'kind' => 'income',
                'category' => 'products',
                'entry_date' => $today,
                'description' => __('Order from the portal — :owner', ['owner' => self::ownerName($row) ?? '']),
                'amount' => self::fromCents($total),
                'vat_amount' => self::fromCents($vat),
                'owner_id' => $row->owner_id,
                'paid_amount' => self::fromCents($method === null ? 0 : $total),
                // Nothing owed is settled; anything else is owed until paid.
                'status' => $total === 0 || $method !== null ? 'paid' : 'unpaid',
            ]);
            if ($method !== null && $total > 0) {
                $this->records->insertWithNewId('payments', [
                    'entry_id' => $entry,
                    'paid_on' => $today,
                    'amount' => self::fromCents($total),
                    'method' => $method,
                ]);
            }
            // The link to what it became, on the row this call just moved.
            $this->orders->move($id, ['collected'], 'collected', ['entry_id' => $entry]);
        });
        Acted::dispatch('order_collected', 'product_orders', $id, self::ownerName($row));

        return $this->show($id);
    }

    /* ----------------------------------------------------------------- inside */

    /**
     * Orders with their lines, as the portal reads them. The lines are asked
     * for by the keys of the orders already narrowed to the reader.
     *
     * @param  array<int, object>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withLines(array $rows): array
    {
        $keys = array_map(fn (object $r) => [(int) $r->user_id, (string) $r->order_id], $rows);
        $byOrder = [];
        foreach ($this->orders->linesOf($keys) as $line) {
            $byOrder[$line->user_id.':'.$line->order_id][] = self::line($line);
        }

        return array_map(fn (object $r) => $this->row($r) + [
            'lines' => $byOrder[$r->user_id.':'.$r->order_id] ?? [],
        ], $rows);
    }

    /**
     * An order as both sides read it. The clinic's `note` is never in it —
     * one shape serves both readers, so anything here is something the owner
     * may see.
     *
     * @return array<string, mixed>
     */
    private function row(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->order_id,
            'status' => (string) $row->status,
            'message' => $row->message === null ? null : (string) $row->message,
            'total' => self::money((string) $row->total),
            'ordered_at' => $row->ordered_at === null ? null : (string) $row->ordered_at,
            'ready_at' => $row->ready_at === null ? null : (string) $row->ready_at,
            'answered_at' => $row->answered_at === null ? null : (string) $row->answered_at,
        ];
    }

    /**
     * The card's read: the shared shape, the owner, the entry it became, and
     * the lines with the material each still links to.
     *
     * @return array<string, mixed>
     */
    private function clinicRow(object $row): array
    {
        return $this->row($row) + [
            'owner_id' => $row->owner_id === null ? null : (string) $row->owner_id,
            'owner' => self::ownerName($row),
            'entry_id' => ($row->entry_id ?? null) === null ? null : (string) $row->entry_id,
            'lines' => array_map(fn (object $l) => self::line($l) + [
                'product_id' => $l->product_id === null ? null : (string) $l->product_id,
            ], $this->orders->lines((string) $row->order_id)),
        ];
    }

    /** @return array<string, mixed> */
    private static function line(object $line): array
    {
        return [
            'name' => (string) $line->product_name,
            'unit' => $line->unit === null ? null : (string) $line->unit,
            'quantity' => (int) $line->quantity,
            'price' => self::money((string) $line->price),
        ];
    }

    /**
     * What was asked for, as [product_id => quantity]: the same material twice
     * is one line, a quantity is a whole number from 1 to MAX_QUANTITY, and an
     * order is 1 to MAX_LINES materials.
     *
     * @return array<string, int>
     */
    private function lines(mixed $raw): array
    {
        $wanted = [];
        foreach (is_array($raw) ? $raw : [] as $line) {
            $id = is_array($line) && is_scalar($line['product_id'] ?? null) ? trim((string) $line['product_id']) : '';
            $quantity = is_array($line) && is_scalar($line['quantity'] ?? null) ? (string) $line['quantity'] : '';
            if ($id === '' || strlen($id) > 30 || ! ctype_digit($quantity) || (int) $quantity < 1) {
                throw new RecordException([__('Every line of an order needs a material and a quantity.')]);
            }
            $wanted[$id] = ($wanted[$id] ?? 0) + (int) $quantity;
            if ($wanted[$id] > self::MAX_QUANTITY) {
                throw new RecordException([__('At most :count of one thing on an order.', ['count' => self::MAX_QUANTITY])]);
            }
        }
        if ($wanted === []) {
            throw new RecordException([__('Choose something to order.')]);
        }
        if (count($wanted) > self::MAX_LINES) {
            throw new RecordException([__('At most :count different things on one order.', ['count' => self::MAX_LINES])]);
        }

        return $wanted;
    }

    /** The owner's words, one line, cut rather than refused. */
    private function message(mixed $raw): string
    {
        $text = is_scalar($raw) ? (string) $raw : '';
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '');

        return mb_substr(trim(preg_replace('/ {2,}/u', ' ', $text) ?? ''), 0, self::MAX_MESSAGE);
    }

    /** The owner as the clinic calls them now, or the name the order kept of a deleted one. */
    private static function ownerName(object $row): ?string
    {
        $name = $row->owner ?? $row->owner_name ?? null;

        return $name === null || $name === '' ? null : (string) $name;
    }

    private static function now(): string
    {
        return CarbonImmutable::now()->format('Y-m-d H:i:s');
    }

    /** A decimal column's value as whole cents (rounded, never truncated). */
    private static function cents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
