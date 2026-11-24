<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\ProductOrderService;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * An owner ordering from the portal, and the clinic answering, against a real
 * database: the order lands under the clinic and is priced off its materials,
 * nothing a prescription is needed for can be ordered, the cap holds, and
 * handing it over moves the stock and writes the books exactly once — while a
 * declined or withdrawn order has moved nothing.
 */
class ProductOrderServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private ProductOrderService $service;

    private object $owner;

    private object $food;

    private object $lead;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        CarbonImmutable::setTestNow('2026-11-24 09:00:00');
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->food = $this->product('Renal diet 2 kg', 'food', '24.80', 10);
        $this->lead = $this->product('Lead', 'consumable', '9.90', 0);
        $this->service = app(ProductOrderService::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function product(string $name, string $category, ?string $price, int $stock, string $portal = 'yes', string $antimicrobial = 'no'): object
    {
        return $this->create('products', ['name' => $name, 'category' => $category, 'price' => $price, 'stock' => $stock,
            'portal' => $portal, 'antimicrobial' => $antimicrobial, 'unit' => 'pack', 'vat_rate' => 24]);
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of(self::EMAIL, [
            (object) ['user_id' => $this->user->id, 'owner_id' => $this->owner->owner_id,
                'clinic' => $this->user->name, 'clinic_email' => $this->user->email],
        ]);
    }

    /** @param  array<int, array{string, int}>  $lines */
    private function order(array $lines = [], string $message = ''): array
    {
        $lines = $lines ?: [[$this->food->product_id, 2], [$this->lead->product_id, 1]];

        return $this->service->place($this->who(), $this->user->id, [
            'lines' => array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines),
            'message' => $message,
        ]);
    }

    private function stockOf(object $product): int
    {
        return (int) Tenant::table('products')->where('product_id', $product->product_id)->value('stock');
    }

    public function test_the_order_lands_under_the_clinic_priced_off_its_materials(): void
    {
        $made = $this->order(message: "Θα περάσω\nτο απόγευμα");

        $this->assertSame('F001', $made['id']);
        $this->assertSame($this->user->id, $made['clinic_id']);
        $this->assertSame('pending', $made['status']);
        $this->assertSame('59.50', $made['total']);
        $this->assertSame('Θα περάσω το απόγευμα', $made['message'], 'one line');
        $this->assertSame([
            ['name' => 'Renal diet 2 kg', 'unit' => 'pack', 'quantity' => 2, 'price' => '24.80'],
            ['name' => 'Lead', 'unit' => 'pack', 'quantity' => 1, 'price' => '9.90'],
        ], $made['lines']);
        $this->assertArrayNotHasKey('note', $made);

        $row = Tenant::table('product_orders')->first();
        $this->assertSame($this->owner->owner_id, $row->owner_id);
        $this->assertSame($this->user->id, (int) $row->owner_user_id);
        // Nothing has moved: an order is an ask.
        $this->assertSame(10, $this->stockOf($this->food));
        $this->assertSame(0, Tenant::table('ledger_entries')->count());
    }

    public function test_the_price_is_the_materials_and_stays_what_the_owner_was_told(): void
    {
        $this->order();
        Tenant::table('products')->where('product_id', $this->food->product_id)->update(['price' => '99.00']);

        $this->assertSame('59.50', $this->service->shop($this->who())['orders'][0]['total']);
    }

    public function test_the_shop_says_whether_there_is_any_and_never_how_many(): void
    {
        $this->product('Amoxicillin', 'medicine', '5.00', 3);
        $this->product('Antibiotic shampoo', 'consumable', '5.00', 3, antimicrobial: 'yes');
        $this->product('Hidden', 'food', '5.00', 3, portal: 'no');

        $shop = $this->service->shop($this->who());

        $this->assertSame(['Lead', 'Renal diet 2 kg'], array_column($shop['products'], 'name'));
        $this->assertSame([false, true], array_column($shop['products'], 'available'));
        $this->assertSame(['clinic_id', 'id', 'name', 'unit', 'category', 'price', 'available'], array_keys($shop['products'][0]));
    }

    public function test_another_practices_price_list_is_not_shown(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->product('Their food', 'food', '1.00', 5));

        $this->assertNotContains('Their food', array_column($this->service->shop($this->who())['products'], 'name'));
    }

    public function test_nothing_a_prescription_is_needed_for_can_be_ordered(): void
    {
        foreach ([
            $this->product('Amoxicillin', 'medicine', '5.00', 3),
            $this->product('Antibiotic shampoo', 'consumable', '5.00', 3, antimicrobial: 'yes'),
            $this->product('Hidden', 'food', '5.00', 3, portal: 'no'),
            $this->product('Unpriced', 'food', null, 3),
        ] as $product) {
            try {
                $this->order([[$product->product_id, 1]]);
                $this->fail("{$product->name} was ordered");
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
        $this->assertSame(0, Tenant::table('product_orders')->count());
    }

    public function test_another_practices_material_cannot_be_ordered_under_this_one(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, fn () => $this->product('Their food', 'food', '1.00', 5));
        // Codes repeat between clinics: give theirs a code this clinic has not got.
        Tenant::act($other->id, fn () => Tenant::table('products')->where('product_id', $theirs->product_id)->update(['product_id' => 'M900']));

        $this->expectException(RecordException::class);
        $this->order([['M900', 1]]);
    }

    public function test_a_clinic_they_are_not_a_client_of_is_a_404(): void
    {
        $other = $this->otherClinic();

        try {
            $this->service->place($this->who(), $other->id, ['lines' => [['product_id' => $this->food->product_id, 'quantity' => 1]]]);
            $this->fail('ordered from a clinic that does not list them');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_bad_lines_are_refused(): void
    {
        foreach ([[], [['product_id' => $this->food->product_id, 'quantity' => 0]],
            [['product_id' => $this->food->product_id, 'quantity' => 'two']],
            [['product_id' => $this->food->product_id, 'quantity' => 60], ['product_id' => $this->food->product_id, 'quantity' => 60]]] as $lines) {
            try {
                $this->service->place($this->who(), $this->user->id, ['lines' => $lines]);
                $this->fail('accepted '.json_encode($lines));
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    public function test_the_same_material_twice_is_one_line(): void
    {
        $made = $this->order([[$this->food->product_id, 1], [$this->food->product_id, 2]]);

        $this->assertCount(1, $made['lines']);
        $this->assertSame(3, $made['lines'][0]['quantity']);
    }

    public function test_the_cap_on_waiting_orders_holds(): void
    {
        for ($i = 0; $i < ProductOrderService::MAX_PENDING; $i++) {
            $this->order();
        }

        $this->expectException(RecordException::class);
        $this->order();
    }

    public function test_withdrawing_works_once_and_only_while_waiting(): void
    {
        $made = $this->order();
        $this->service->withdraw($this->who(), $this->user->id, $made['id']);
        $this->assertSame('withdrawn', Tenant::table('product_orders')->value('status'));

        try {
            $this->service->withdraw($this->who(), $this->user->id, $made['id']);
            $this->fail('withdrawn twice');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function test_ready_then_collected_moves_the_stock_and_writes_the_books_once(): void
    {
        $id = $this->order()['id'];

        $this->assertSame('ready', $this->service->ready($id)['status']);
        $this->assertSame(10, $this->stockOf($this->food), 'set aside is not handed over');

        $done = $this->service->collect($id, 'card');

        $this->assertSame('collected', $done['status']);
        $this->assertSame(8, $this->stockOf($this->food));
        $this->assertSame(0, $this->stockOf($this->lead), 'never below nothing');
        $entry = Tenant::table('ledger_entries')->first();
        $this->assertSame($done['entry_id'], $entry->entry_id);
        $this->assertSame('income', $entry->kind);
        $this->assertSame('products', $entry->category);
        $this->assertSame('59.50', $entry->amount);
        $this->assertSame('11.52', $entry->vat_amount);
        $this->assertSame('59.50', $entry->paid_amount);
        $this->assertSame('paid', $entry->status);
        $this->assertSame($this->owner->owner_id, $entry->owner_id);
        $this->assertSame('2026-11-24', $entry->entry_date);
        $payment = Tenant::table('payments')->first();
        $this->assertSame('card', $payment->method);
        $this->assertSame('59.50', $payment->amount);

        try {
            $this->service->collect($id, 'cash');
            $this->fail('handed over twice');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertSame(8, $this->stockOf($this->food));
        $this->assertSame(1, Tenant::table('ledger_entries')->count());
        $this->assertSame(1, Tenant::table('payments')->count());
    }

    public function test_collected_without_a_payment_is_owed(): void
    {
        $done = $this->service->collect($this->order()['id'], null);

        $entry = Tenant::table('ledger_entries')->where('entry_id', $done['entry_id'])->first();
        $this->assertSame('unpaid', $entry->status);
        $this->assertSame('0.00', $entry->paid_amount);
        $this->assertSame(0, Tenant::table('payments')->count());
    }

    public function test_a_declined_order_moved_nothing_and_cannot_be_collected(): void
    {
        $id = $this->order()['id'];

        $this->assertSame('declined', $this->service->decline($id)['status']);
        $this->assertSame(10, $this->stockOf($this->food));
        $this->assertSame(0, Tenant::table('ledger_entries')->count());

        $this->expectException(RecordException::class);
        $this->service->collect($id, 'cash');
    }

    public function test_the_card_reads_the_lines_and_the_owner(): void
    {
        $id = $this->order()['id'];

        $card = $this->service->show($id);

        $this->assertSame('Μαρία Παπαδοπούλου', $card['owner']);
        $this->assertSame($this->food->product_id, $card['lines'][0]['product_id']);
        $this->assertSame(1, $this->service->waiting());
    }

    public function test_an_order_outlives_its_owner_and_its_materials(): void
    {
        $id = $this->order()['id'];
        DB::table('products')->where('user_id', $this->user->id)->where('product_id', $this->food->product_id)->delete();

        $card = $this->service->show($id);

        $this->assertNull($card['lines'][0]['product_id']);
        $this->assertSame('Renal diet 2 kg', $card['lines'][0]['name']);
        // Collecting it still takes what can be taken and writes the books.
        $this->assertSame('collected', $this->service->collect($id, null)['status']);
    }
}
