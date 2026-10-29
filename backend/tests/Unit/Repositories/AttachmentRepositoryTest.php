<?php

namespace Tests\Unit\Repositories;

use App\Repositories\AttachmentRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class AttachmentRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_listing_leaves_out_photos_storage_paths_and_binds_ids(): void
    {
        $q = $this->captureQueries(fn () => (new AttachmentRepository)->forPatient("P1' OR 1=1", 'H001'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('left join `clinical_history` as `h` on `h`.`record_id` = `a`.`record_id` and `h`.`user_id` = `a`.`user_id`', $sql);
        $this->assertStringContainsString('where `a`.`user_id` = ? and `a`.`patient_id` = ? and `a`.`kind` != ? and `a`.`record_id` = ?', $sql);
        $this->assertStringNotContainsString('`a`.`path`', $sql);
        $this->assertStringNotContainsString('sha256', $sql);
        $this->assertSame([self::TENANT, "P1' OR 1=1", 'photo', 'H001'], $this->bindingsOf($q));
    }

    public function test_the_sync_reads_every_clinic_s_files_with_their_size_and_checksum(): void
    {
        $q = $this->captureQueries(fn () => (new AttachmentRepository)->everyFile());
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('select `id`, `path`, `size`, `sha256` from `attachments` order by `id` asc', $sql);
        // Site-wide maintenance: the one attachments query that is not a clinic's.
        $this->assertStringNotContainsString('user_id', $sql);
        $this->assertSame([], $this->bindingsOf($q));
    }

    public function test_photo_and_visit_checks(): void
    {
        $q = $this->captureQueries(fn () => [(new AttachmentRepository)->photo('P001'), (new AttachmentRepository)->visitBelongsTo('H001', 'P001')]);
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('from `attachments` where `attachments`.`user_id` = ? and `patient_id` = ? and `kind` = ? order by `id` desc limit 1', $sql);
        $this->assertStringContainsString('from `clinical_history` where `clinical_history`.`user_id` = ? and `record_id` = ? and `patient_id` = ?', $sql);
    }
}
