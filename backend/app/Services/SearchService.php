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
     */
    public const TABLES = ['patients', 'owners', 'appointments', 'prescriptions', 'products'];

    /** At most this many from each, which is what keeps it a way in. */
    public const PER_TABLE = 5;

    /**
     * Below this nothing is looked for at all: one letter matches most of a
     * clinic, which is five tables scanned to answer nothing anybody asked.
     */
    public const MIN_LENGTH = 2;

    public function __construct(private RecordService $records) {}

    /**
     * @return list<array{table: string, id: string, label: string}>
     */
    public function search(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < self::MIN_LENGTH) {
            return [];
        }
        $hits = [];
        foreach (self::TABLES as $table) {
            foreach ($this->records->search($table, $q, self::PER_TABLE) as $hit) {
                $hits[] = ['table' => $table, 'id' => $hit['id'], 'label' => $hit['label']];
            }
        }

        return $hits;
    }
}
