<?php

namespace Tests\Feature;

use App\Livewire\Khata\Show;
use App\Models\Attendance;
use App\Models\CashCollection;
use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use App\Services\Khata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** App 2.3: every entry can be edited and deleted. */
class EditDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Customer $c;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-28 12:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Sanctum::actingAs($this->owner = User::factory()->create(['role' => 'owner']));
        $this->c = Customer::create(['name' => 'Ravi', 'mobile' => '9876543210']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_edit_credit_and_swap_or_remove_photo(): void
    {
        $e = Khata::credit($this->c, 500, $this->owner, ['date' => '2026-12-20', 'photo' => UploadedFile::fake()->image('a.jpg')]);
        $old = $e->photo_path;
        $url = "/api/v1/khata/entries/{$e->id}";

        $this->post($url, ['_method' => 'PUT', 'amount' => 650, 'date' => '2026-12-21', 'due_date' => '2026-12-30', 'note' => 'Cake',
            'photo' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['balance' => 650, 'data' => ['amount' => 650, 'date' => '2026-12-21', 'due_date' => '2026-12-30', 'note' => 'Cake']]);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($new = $e->fresh()->photo_path);

        $this->putJson($url, ['amount' => 650, 'date' => '2026-12-21'])->assertOk()->assertJsonPath('data.due_date', null);
        Storage::disk('local')->assertExists($new); // untouched unless asked
        $this->putJson($url, ['amount' => 650, 'date' => '2026-12-21', 'remove_photo' => true])->assertJsonPath('data.photo_url', null);
        Storage::disk('local')->assertMissing($new);

        $this->putJson($url, ['amount' => 0, 'date' => '2026-12-21'])->assertJsonValidationErrors('amount');
        $this->putJson($url, ['amount' => 5, 'date' => '2026-12-29'])->assertJsonValidationErrors('date');
    }

    public function test_editing_a_payment_moves_money_between_days(): void
    {
        Setting::put('khata_in_sales', '1');
        $e = Khata::payment($this->c, 300, 'cash', $this->owner, ['date' => '2026-12-27']);
        $this->assertEquals(300, CashCollection::whereDate('date', '2026-12-27')->value('cash'));

        $this->putJson("/api/v1/khata/entries/{$e->id}", ['amount' => 200, 'date' => '2026-12-28', 'mode' => 'upi'])->assertOk()->assertJson(['balance' => -200]);
        $this->assertEquals(0, (float) CashCollection::whereDate('date', '2026-12-27')->value('total'));
        $this->assertEquals(200, CashCollection::whereDate('date', '2026-12-28')->value('upi'));
        $this->putJson("/api/v1/khata/entries/{$e->id}", ['amount' => 200, 'date' => '2026-12-28'])->assertJsonValidationErrors('mode');
    }

    public function test_credit_from_a_bill_keeps_amount_and_date(): void
    {
        $o = Order::create(['type' => 'counter', 'status' => 'completed', 'total' => 90, 'created_by' => $this->owner->id]);
        $e = Khata::credit($this->c, 90, $this->owner, ['date' => '2026-12-20', 'order_id' => $o->id]);
        $this->putJson("/api/v1/khata/entries/{$e->id}", ['amount' => 5, 'date' => '2026-12-28', 'due_date' => '2026-12-31', 'note' => 'x'])->assertOk()
            ->assertJson(['balance' => 90, 'data' => ['amount' => 90, 'date' => '2026-12-20', 'due_date' => '2026-12-31', 'note' => 'x']]);
    }

    public function test_customer_edit_and_delete_rules(): void
    {
        Customer::create(['name' => 'Mina', 'mobile' => '9000000001']);
        $url = "/api/v1/khata/{$this->c->id}";
        $this->putJson($url, ['name' => 'Ravi K', 'mobile' => '+91 98765 43211'])->assertOk();
        $this->assertSame(['Ravi K', '9876543211'], [$this->c->fresh()->name, $this->c->fresh()->mobile]);
        $this->putJson($url, ['name' => 'Ravi', 'mobile' => '9000000001'])->assertJsonValidationErrors('mobile');

        $e = Khata::credit($this->c, 10, $this->owner);
        $this->deleteJson($url)->assertJsonValidationErrors('customer');
        Khata::delete($e);
        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->deleteJson($url)->assertForbidden();
        Sanctum::actingAs($this->owner);
        $this->deleteJson($url)->assertOk();
        $this->assertModelMissing($this->c);
    }

    public function test_staff_delete_keeps_history(): void
    {
        $new = fn ($n) => Staff::create(['name' => $n, 'joining_date' => '2026-12-01', 'salary_type' => 'monthly', 'salary_amount' => 9000, 'is_active' => true]);
        $a = $new('Wrong entry');
        $b = $new('Asha');
        Attendance::create(['staff_id' => $b->id, 'date' => '2026-12-10', 'status' => 'P']);

        $this->deleteJson("/api/v1/staff/{$a->id}")->assertOk()->assertJson(['deactivated' => false]);
        $this->assertModelMissing($a);
        $this->deleteJson("/api/v1/staff/{$b->id}")->assertOk()->assertJson(['deactivated' => true]);
        $this->assertFalse($b->fresh()->is_active);
        $this->assertSame('2026-12-28', $b->fresh()->leaving_date->toDateString());
        $this->assertSame(1, Attendance::where('staff_id', $b->id)->count());

        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->deleteJson("/api/v1/staff/{$b->id}")->assertForbidden();
    }

    public function test_customer_without_entries_is_listed(): void
    {
        $this->getJson('/api/v1/khata?show=all')->assertOk()->assertJsonPath('counts.all', 1)->assertJsonPath('data.0.name', 'Ravi')
            ->assertJsonPath('data.0.balance', 0)->assertJsonPath('data.0.last_date', '2026-12-28');
        $this->getJson('/api/v1/khata?show=due')->assertJsonPath('counts.due', 0)->assertJsonCount(0, 'data');

        // nobody owes: the page opens on All; once someone owes, on To collect
        Livewire::actingAs($this->owner)->test(\App\Livewire\Khata\Index::class)->assertSet('show', 'all')->assertSee('Ravi')->assertSee('No entries yet');
        $m = Customer::create(['name' => 'Mina']);
        Khata::credit($m, 50, $this->owner);
        Livewire::actingAs($this->owner)->test(\App\Livewire\Khata\Index::class)->assertSet('show', 'due')->assertSee('Mina')->assertDontSee('Ravi');
    }

    public function test_month_without_attendance_is_an_empty_object(): void
    {
        $s = Staff::create(['name' => 'Asha', 'joining_date' => '2026-12-01', 'salary_type' => 'monthly', 'salary_amount' => 9000, 'is_active' => true]);
        $url = "/api/v1/staff/{$s->id}/attendance?month=2026-12";
        $this->assertStringContainsString('"data":{}', $this->getJson($url)->assertOk()->getContent());
        Attendance::create(['staff_id' => $s->id, 'date' => '2026-12-10', 'status' => 'P']);
        $this->getJson($url)->assertJson(['data' => ['2026-12-10' => 'P']]);
    }

    public function test_website_edits_entry_and_customer(): void
    {
        $e = Khata::credit($this->c, 100, $this->owner, ['date' => '2026-12-20', 'note' => 'Old']);
        Livewire::actingAs($this->owner)->test(Show::class, ['customer' => $this->c])
            ->call('edit', $e->id)->assertSet('amount', '100')->assertSee('Edit: You gave on credit')
            ->set('amount', '120')->set('note', 'New')->call('save')->assertHasNoErrors()->assertSet('form', null)->assertSee('120')
            ->call('editCustomer')->set('name', 'Ravi S')->call('saveCustomer')->assertHasNoErrors()->assertSee('Ravi S')
            ->call('deleteCustomer')->assertHasErrors('customer')
            ->call('open', 'payment')->assertSet('editingId', null);
        $this->assertSame(1, CustomerEntry::count());
        $this->assertEquals(120, $e->fresh()->amount);
    }
}
