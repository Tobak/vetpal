<?php

namespace App\Services;

/**
 * What one box at the top of the page finds: the records of the clinic whose
 * name, code, phone or any other column a list draws matches what was typed —
 * across the tables at once, so a clinic answering the phone about Λούνα types
 * her name and not the menu first.
 *
 * It is a way **in** and not a list: a few of each table, in the order the
 * tables are read in (the animal, then whose it is, then its hours, then the
 * shelf), and every list is still there with its own search, its sorting and
 * its paging for the question this one is too small for.
 *
 * All of the finding is RecordService::search()'s, which is where searching a
 * table already lived — so a column left off a list is left out of this too
 * (SKILLS §2), and the tenant is the one every repository goes through.
 *
 * **A pack's barcode is read as one** (StockService::scan): typed off the box,
 * scanned by a USB scanner or by a phone paired as one [455]. A material's
 * barcode is off its list, so no text search would find it, and a 2D code is
 * a run of fields no column holds — so the code is read the GS1 way and its
 * lot and its material come first. What it found **not** goes back with the
 * answers (`pack`), so the box can offer the material or the lot as new.
 */
class SearchService
{
    /**
     * The tables it looks in, in the order it shows them: the animal, whose it
     * is, its hours, the prescriptions written for it, then the shelf.
     *
     * Prescriptions are here because they are in no menu (they are written and
     * read on the animal's card), and a document kept for five years has to be
     * findable without one — a pharmacy ringing about «Q014», or a code read
     * off a sheet. The pet's name finds them too, after the pet herself.
     *
     * Batches, last, by their lot number: a recall names a lot, and a lot
     * number read off a pack is what is in the clinic's hand.
     */
    public const TABLES = ['patients', 'owners', 'appointments', 'prescriptions', 'products', 'stock_batches'];

    /** At most this many from each, which is what keeps it a way in. */
    public const PER_TABLE = 5;

    /**
     * Below this nothing is looked for at all: one letter matches most of a
     * clinic, which is five tables scanned to answer nothing anybody asked.
     */
    public const MIN_LENGTH = 2;

    public function __construct(private RecordService $records, private StockService $stock) {}

    /**
     * @return list<array{table: string, id: string, label: string}>
     */
    public function search(string $q): array
    {
        return $this->results($q)['hits'];
    }

    /**
     * The hits, and — where what was typed is a pack's barcode — the pack as
     * StockService::scan reads it, with the clinic's material and lot or null
     * where it has neither.
     *
     * @return array{hits: list<array{table: string, id: string, label: string}>, pack: ?array}
     */
    public function results(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < self::MIN_LENGTH) {
            return ['hits' => [], 'pack' => null];
        }
        $pack = $this->stock->scan($q);
        $hits = [];
        if ($pack !== null) {
            // The lot before its material: a lot is the narrower answer, and the one a 2D code is scanned for.
            if ($pack['batch'] !== null && $pack['product'] !== null) {
                $hits[] = ['table' => 'stock_batches', 'id' => (string) $pack['batch']['batch_id'],
                    'label' => $pack['batch']['lot_number'].' — '.$pack['product']['name']];
            }
            if ($pack['product'] !== null) {
                $hits[] = ['table' => 'products', 'id' => (string) $pack['product']['product_id'], 'label' => (string) $pack['product']['name']];
            } elseif ($pack['lot'] !== null) {
                // No material carries the barcode, but the lot may already be in, typed
                // by hand under a material whose barcode nobody entered: found by the lot.
                foreach ($this->stock->batchesWithLot($pack['lot'], self::PER_TABLE) as $b) {
                    $hits[] = ['table' => 'stock_batches', 'id' => $b['batch_id'], 'label' => $b['lot_number'].' — '.$b['name']];
                }
            }
        }
        $seen = array_flip(array_map(fn (array $h) => $h['table'].'|'.$h['id'], $hits));
        foreach (self::TABLES as $table) {
            foreach ($this->records->search($table, $q, self::PER_TABLE) as $hit) {
                if (! isset($seen[$table.'|'.$hit['id']])) {
                    $hits[] = ['table' => $table, 'id' => $hit['id'], 'label' => $hit['label']];
                }
            }
        }

        return ['hits' => $hits, 'pack' => $pack];
    }
}
