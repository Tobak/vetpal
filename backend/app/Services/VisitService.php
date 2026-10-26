<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Repositories\RecordRepository;

/**
 * A visit (clinical history entry) saved together with the materials used in
 * it, in one transaction: the rows given replace the visit's uses (an
 * existing usage_id is updated, a row without one is added, a use not
 * given any more is deleted). Each use goes through RecordService, so it is
 * validated (no expired lot) and moves the stock; any problem — the visit's
 * or a row's — saves nothing.
 */
class VisitService
{
    private const USAGE_FIELDS = ['product_id', 'batch_id', 'quantity', 'notes'];

    public function __construct(private RecordService $records, private RecordRepository $repo) {}

    /**
     * @param  string|null  $id  null: a new visit
     * @param  mixed  $materials  the uses: [{usage_id?, product_id, batch_id?, quantity, notes?}]
     * @return array{id: string, data: array}
     *
     * @throws RecordException 422 with every problem found (rows numbered from 1), 404 for an unknown visit
     */
    public function save(?string $id, array $input, mixed $materials): array
    {
        $rows = is_array($materials) ? array_values(array_filter($materials, 'is_array')) : [];

        return $this->repo->transaction(function () use ($id, $input, $rows) {
            if ($id === null) {
                $id = $this->records->create('clinical_history', $input)['id'];
            } else {
                $this->records->update('clinical_history', $id, $input);
            }
            $existing = $this->repo->pluckWhereIn('stock_usage', 'record_id', [$id], 'usage_id');
            $kept = [];
            $errors = [];
            foreach ($rows as $i => $row) {
                $data = ['record_id' => $id] + array_intersect_key($row, array_flip(self::USAGE_FIELDS));
                $usageId = in_array($row['usage_id'] ?? null, $existing, true) ? $row['usage_id'] : null;
                try {
                    if ($usageId !== null) {
                        $this->records->update('stock_usage', $usageId, $data);
                        $kept[] = $usageId;
                    } else {
                        $this->records->create('stock_usage', $data);
                    }
                } catch (RecordException $e) {
                    foreach ($e->errors as $error) {
                        $errors[] = __('Material :n: :error', ['n' => $i + 1, 'error' => $error]);
                    }
                }
            }
            foreach (array_diff($existing, $kept) as $removed) {
                $this->records->delete('stock_usage', $removed);
            }
            if ($errors) {
                throw new RecordException($errors); // rolls the visit and every use back
            }

            return ['id' => $id, 'data' => $this->repo->find('clinical_history', $id)];
        });
    }
}
