<?php

namespace Tests\Feature\Services;

use App\Services\AdminUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class AdminUserServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_a_colleague_is_a_row_of_their_own_named_with_their_practice(): void
    {
        $this->seedClinic();
        $this->user->forceFill(['clinic_name' => 'Κτηνιατρείο Αθηνών'])->save();
        $nurse = $this->subUser($this->user, 'nurse@example.com');

        $page = app(AdminUserService::class)->page(['q' => 'Αθηνών']);

        $this->assertSame(2, $page['total']);
        $byId = collect($page['data'])->keyBy('id');
        $this->assertSame('colleague', $byId[$nurse->id]['role']);
        $this->assertSame('Κτηνιατρείο Αθηνών', $byId[$nurse->id]['clinic']);
        $this->assertSame($this->user->id, $byId[$nurse->id]['clinic_id']);
        $this->assertSame('holder', $byId[$this->user->id]['role']);
    }

    public function test_a_percent_sign_is_a_character_and_not_a_wildcard(): void
    {
        $this->seedClinic();

        $this->assertSame(0, app(AdminUserService::class)->page(['q' => '%'])['total']);
    }
}
