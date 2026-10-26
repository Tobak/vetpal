<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class VisitControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_needs_a_login(): void
    {
        $this->postJson('/api/visits', [])->assertUnauthorized();
    }

    public function test_a_visit_and_its_materials_through_the_api(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient()->patient_id;
        $product = $this->create('products', ['name' => 'Gauze', 'category' => 'consumable', 'stock' => 10]);

        $id = $this->api()->postJson('/api/visits', ['patient_id' => $patient, 'visit_date' => '2026-10-20',
            'materials' => [['product_id' => $product->product_id, 'quantity' => 3]]])
            ->assertCreated()->json('data.record_id');
        $this->api()->getJson("/api/records/stock_usage?record_id=$id")->assertOk()->assertJsonPath('total', 1);
        $this->api()->getJson("/api/records/products/{$product->product_id}")->assertJsonPath('data.stock', 7);

        $this->api()->putJson("/api/visits/$id", ['patient_id' => $patient, 'visit_date' => '2026-10-20', 'materials' => [['product_id' => $product->product_id, 'quantity' => 0]]])
            ->assertUnprocessable()->assertJsonPath('errors.0', 'Material 1: Quantity: must be between 1 and 999999');
        $this->api()->putJson('/api/visits/H999', ['patient_id' => $patient, 'visit_date' => '2026-10-20'])->assertNotFound();
    }
}
