<?php

namespace App\Repositories;

use App\Services\StockService;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Orders from the portal, read from both sides of the fence — the shape of
 * App\Repositories\AppointmentRequestRepository, and for the same reasons.
 *
 * The owner's side is narrowed to the (clinic, owner) pairs their address
 * resolved to, through Concerns\NarrowsToOwner and nothing else. An order
 * hangs off the owner directly, so it is narrowed on its own row; its lines
 * hang off neither and are read by the (clinic, order) keys of orders
 * **already** narrowed that way, both halves bound, an empty set asking
 * nothing. What is for sale is read by clinic alone, from the clinics the
 * reader is a client of — a price list is the practice's to show to any of
 * its clients — and never the stock figure, the cost or anything of a batch.
 *
 * The clinic's side is an ordinary tenant query. Nothing here updates through
 * a join: a state moves by one conditional UPDATE with the states it may move
 * from in the where, so it moves exactly once however many people press.
 *
 * PortalRepository stays write-free; the order itself is inserted through
 * RecordRepository::insertWithNewId inside Tenant::act
 * (App\Services\ProductOrderService), numbered and keyed as a clinic's row.
 */
class ProductOrderRepository
{
    use Concerns\NarrowsToOwner;

    /** What either side reads of an order. The clinic's `note` is not among them. */
    private const COLUMNS = ['o.user_id', 'o.order_id', 'o.owner_id', 'o.owner_name', 'o.status', 'o.message',
        'o.total', 'o.ordered_at', 'o.ready_at', 'o.answered_at'];

    /* ------------------------------------------------------- the owner's side */

    /**
     * What the reader's clinics offer in the portal: name, unit, category,
     * price and whether there is any on the shelf — never how many.
     *
     * @return array<int, object>
     */
    public function catalogue(PortalOwner $who): array
    {
        $clinics = array_values(array_unique(array_column($who->pairs(), 'user_id')));
        if ($clinics === []) {
            return [];
        }

        return $this->onSale(DB::table('products as m'))
            ->whereIn('m.user_id', $clinics)
            ->orderBy('m.user_id')->orderBy('m.name')->orderBy('m.product_id')
            ->select('m.user_id', 'm.product_id', 'm.name', 'm.unit', 'm.category', 'm.price')
            ->selectRaw('(m.stock > 0) as available')
            ->get()->all();
    }

    /** Whether any of the reader's clinics sells anything in the portal at all. */
    public function anyOnSale(PortalOwner $who): bool
    {
        $clinics = array_values(array_unique(array_column($who->pairs(), 'user_id')));

        return $clinics !== [] && $this->onSale(DB::table('products as m'))->whereIn('m.user_id', $clinics)->exists();
    }

    /**
     * Those of one clinic's materials an owner may order now, by code, as
     * they stand: an order is priced off these and never off the request.
     *
     * @param  string[]  $ids
     * @return array<string, object> keyed by product_id
     */
    public function saleable(int $clinicId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->onSale(DB::table('products as m'))
            ->where('m.user_id', $clinicId)
            ->whereIn('m.product_id', $ids)
            ->select('m.product_id', 'm.name', 'm.unit', 'm.price', 'm.vat_rate')
            ->get()->keyBy('product_id')->all();
    }

    /**
     * The reader's own orders, newest first — every clinic's.
     *
     * @return array<int, object>
     */
    public function forOwner(PortalOwner $who, int $limit): array
    {
        return $this->theirs(DB::table('product_orders as o'), 'o', $who)
            ->orderByDesc('o.ordered_at')->orderByDesc('o.order_id')
            ->limit($limit)
            ->select(self::COLUMNS)
            ->get()->all();
    }

    /**
     * The lines of orders already narrowed to the reader, by their
     * (clinic, order) keys — both halves bound; no keys, no query.
     *
     * @param  list<array{int, string}>  $keys
     * @return array<int, object>
     */
    public function linesOf(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return DB::table('product_order_lines as l')
            ->where(function (Builder $w) use ($keys) {
                foreach ($keys as [$clinicId, $orderId]) {
                    $w->orWhere(fn (Builder $one) => $one->where('l.user_id', $clinicId)->where('l.order_id', $orderId));
                }
            })
            ->orderBy('l.id')
            ->select('l.user_id', 'l.order_id', 'l.product_id', 'l.product_name', 'l.unit', 'l.quantity', 'l.price', 'l.vat_rate')
            ->get()->all();
    }

    /** How many of their orders that clinic has not answered — the cap. $at is one clinic's pair. */
    public function countPending(PortalOwner $at): int
    {
        return $this->theirs(DB::table('product_orders as o'), 'o', $at)
            ->where('o.status', 'pending')
            ->count();
    }

    /** One of theirs by its code, or null — which is every answer to a code that is not theirs. */
    public function findForOwner(PortalOwner $at, string $id): ?object
    {
        return $this->theirs(DB::table('product_orders as o'), 'o', $at)
            ->where('o.order_id', $id)
            ->select(self::COLUMNS)
            ->first();
    }

    /** The owner taking one back, once it was proved theirs; whether this call was the one. */
    public function withdraw(int $clinicId, string $id, string $when): bool
    {
        return DB::table('product_orders')
            ->where('user_id', $clinicId)
            ->where('order_id', $id)
            ->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'answered_at' => $when]) > 0;
    }

    /**
     * An order's lines, written beside the order inside Tenant::act — the
     * clinic is the tenant's, never the caller's.
     *
     * @param  list<array{product_id: ?string, product_name: string, unit: ?string, quantity: int, price: string, vat_rate: int}>  $lines
     */
    public function addLines(string $orderId, array $lines): void
    {
        $clinic = Tenant::id();
        DB::table('product_order_lines')->insert(array_map(fn (array $line) => [
            'user_id' => $clinic,
            'order_id' => $orderId,
            'product_user_id' => $line['product_id'] === null ? null : $clinic,
        ] + $line, $lines));
    }

    /* ------------------------------------------------- the clinic's own side */

    /** How many the clinic has not answered: the badge's one indexed COUNT. */
    public function pendingCount(): int
    {
        return Tenant::table('product_orders as o')->where('o.status', 'pending')->count();
    }

    /** One of the clinic's own, or null. */
    public function find(string $id): ?object
    {
        return Tenant::table('product_orders as o')
            ->leftJoin('owners as w', fn ($j) => Tenant::on($j, 'w.owner_id', 'o.owner_id'))
            ->where('o.order_id', $id)
            ->select([...self::COLUMNS, 'o.entry_id', DB::raw('coalesce(w.name, o.owner_name) as owner')])
            ->first();
    }

    /** @return array<int, object> one of the clinic's orders' lines, in the order they were written */
    public function lines(string $id): array
    {
        return Tenant::table('product_order_lines as l')
            ->where('l.order_id', $id)
            ->orderBy('l.id')
            ->select('l.product_id', 'l.product_name', 'l.unit', 'l.quantity', 'l.price', 'l.vat_rate')
            ->get()->all();
    }

    /**
     * Move one from any of $from to $to, writing $values with it; whether
     * this call was the one that moved it. Tenant::links adds the user copy
     * of the entry link, which is what lets the database clear it.
     *
     * @param  string[]  $from
     * @param  array<string, mixed>  $values
     */
    public function move(string $id, array $from, string $to, array $values): bool
    {
        return Tenant::table('product_orders')
            ->where('order_id', $id)
            ->whereIn('status', $from)
            ->update(Tenant::links('product_orders', ['status' => $to] + $values)) > 0;
    }

    /**
     * Materials an owner may order: offered, priced, and nothing a
     * prescription is needed for — the validator's rule asked again on every
     * read, so a row that slipped past it (an import, an older save) is still
     * never sold.
     */
    private function onSale(Builder $query): Builder
    {
        return $query->where('m.portal', 'yes')
            ->whereNotNull('m.price')
            ->whereIn('m.category', StockService::SOLD_IN_PORTAL)
            ->where('m.antimicrobial', '!=', 'yes');
    }
}
