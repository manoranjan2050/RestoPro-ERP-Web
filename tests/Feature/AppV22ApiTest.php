<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\CashCollection;
use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Endpoints added for app 2.2: customer khata, revenue log, attendance month overview. */
class AppV22ApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-27 12:00:00');
        Storage::fake('local');
        Sanctum::actingAs($this->owner = User::factory()->create(['role' => 'owner']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sale(string $date, float $cash, float $upi = 0, float $online = 0): void
    {
        CashCollection::create(['date' => $date, 'cash' => $cash, 'upi' => $upi, 'online' => $online, 'total' => $cash + $upi + $online, 'created_by' => $this->owner->id]);
    }

    public function test_khata_from_new_customer_to_paid(): void
    {
        $id = $this->postJson('/api/v1/khata/customers', ['name' => 'Ravi', 'mobile' => '+91 98765 43210'])->assertCreated()->json('id');
        $this->postJson('/api/v1/khata/customers', ['name' => 'Other', 'mobile' => '9876543210'])->assertOk()->assertJson(['id' => $id, 'name' => 'Ravi', 'existing' => true]);

        $r = $this->post("/api/v1/khata/$id/entries", ['type' => 'credit', 'amount' => 500, 'date' => '2026-12-20', 'due_date' => '2026-12-25',
            'note' => 'Cake', 'photo' => UploadedFile::fake()->image('bill.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJson(['balance' => 500]);
        $this->assertStringContainsString('Ravi', $r->json('message.text'));
        $this->assertStringNotContainsString('₹', $r->json('message.sms'));
        $this->get($r->json('data.photo_url'))->assertOk();

        $this->getJson('/api/v1/khata?show=late')->assertOk()->assertJsonPath('totals.due', 500)->assertJsonPath('counts.late', 1)
            ->assertJsonPath('data.0.next_due', '2026-12-25')->assertJsonPath('data.0.late', true);

        $this->postJson("/api/v1/khata/$id/entries", ['type' => 'payment', 'amount' => 200, 'date' => '2026-12-27'])->assertJsonValidationErrors('mode');
        $this->postJson("/api/v1/khata/$id/entries", ['type' => 'payment', 'amount' => 200, 'date' => '2026-12-27', 'mode' => 'upi'])->assertCreated()->assertJson(['balance' => 300]);
        $this->postJson("/api/v1/khata/$id/entries", ['type' => 'credit', 'amount' => 5, 'date' => '2026-12-28'])->assertJsonValidationErrors('date');

        $s = $this->getJson("/api/v1/khata/$id")->assertOk()->assertJson(['balance' => 300, 'given' => 500, 'got' => 200])->assertJsonCount(2, 'rows');
        $this->assertSame('payment', $s->json('rows.0.type'));
        $this->assertStringContainsString($s->json('share.url'), $s->json('reminder.text'));
        $this->get($s->json('pdf_url'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson('/api/v1/khata/entries/'.$s->json('rows.0.id').'/message')->assertOk()->assertJsonStructure(['text', 'sms']);
        $this->postJson("/api/v1/khata/$id/reminded")->assertOk();
        $this->assertNotNull(Customer::find($id)->reminded_at);
    }

    public function test_khata_share_link_controls(): void
    {
        $c = Customer::create(['name' => 'Mina']);
        $old = $this->postJson("/api/v1/khata/{$c->id}/share", ['pin' => '1234'])->assertOk()->assertJson(['enabled' => true, 'has_pin' => true])->json('url');
        $new = $this->postJson("/api/v1/khata/{$c->id}/share", ['regenerate' => true, 'remove_pin' => true])->assertJson(['has_pin' => false])->json('url');
        $this->assertNotSame($old, $new);
        $this->postJson("/api/v1/khata/{$c->id}/share", ['enabled' => false])->assertJson(['enabled' => false, 'url' => null]);
        $this->postJson("/api/v1/khata/{$c->id}/share", ['pin' => '12'])->assertJsonValidationErrors('pin');
    }

    public function test_only_owner_deletes_entries_and_cashier_has_no_khata(): void
    {
        $c = Customer::create(['name' => 'Mina']);
        $e = CustomerEntry::create(['customer_id' => $c->id, 'type' => 'credit', 'amount' => 50, 'date' => '2026-12-27', 'created_by' => $this->owner->id]);

        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->deleteJson("/api/v1/khata/entries/{$e->id}")->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']));
        $this->getJson('/api/v1/khata')->assertForbidden();
        $this->getJson('/api/v1/revenue')->assertForbidden();
        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/v1/khata/entries/{$e->id}")->assertOk()->assertJson(['balance' => 0]);
    }

    public function test_revenue_figures_growth_and_files(): void
    {
        $this->sale('2026-11-05', 1000);
        $this->sale('2026-11-30', 9999); // after the 27th: not part of the comparison
        $this->sale('2026-12-01', 600, 300, 100);
        $this->sale('2026-12-08', 500);

        $r = $this->getJson('/api/v1/revenue?preset=month')->assertOk()
            ->assertJson(['from' => '2026-12-01', 'to' => '2026-12-27', 'totals' => ['total' => 1500, 'days' => 2],
                'summary' => ['average' => 750, 'growth' => 50, 'digital_share' => 26.7, 'previous' => ['from' => '2026-11-01', 'to' => '2026-11-27', 'total' => 1000]]])
            ->assertJsonCount(27, 'series.values')->assertJsonPath('weekdays.1.average', 750);

        foreach (['pdf' => 'application/pdf', 'csv' => 'text/csv; charset=UTF-8'] as $f => $type) {
            $this->get($r->json("downloads.$f"))->assertOk()->assertHeader('content-type', $type);
        }
        $this->get($r->json('downloads.xlsx'))->assertOk();

        $this->getJson('/api/v1/revenue?preset=last_month')->assertJson(['summary' => ['previous' => ['from' => '2026-10-01', 'to' => '2026-10-31'], 'growth' => null]]);
        $this->getJson('/api/v1/revenue?preset=custom')->assertJsonValidationErrors(['from', 'to']);
        $this->getJson('/api/v1/revenue?preset=custom&from=2026-12-08&to=2026-12-09')->assertJson(['totals' => ['total' => 500], 'summary' => ['previous' => ['from' => '2026-12-06', 'to' => '2026-12-07']]]);
        $this->getJson('/api/v1/revenue?preset=today')->assertOk()->assertJsonPath('totals.total', 0);
    }

    public function test_attendance_month_shows_missed_days_and_past_day_can_be_filled(): void
    {
        $a = Staff::create(['name' => 'Asha', 'joining_date' => '2026-12-01', 'salary_type' => 'monthly', 'salary_amount' => 9000, 'is_active' => true]);
        Staff::create(['name' => 'Bala', 'joining_date' => '2026-12-25', 'salary_type' => 'daily', 'salary_amount' => 300, 'is_active' => true]);
        Attendance::create(['staff_id' => $a->id, 'date' => '2026-12-25', 'status' => 'P']);

        $r = $this->getJson('/api/v1/attendance/month?month=2026-12')->assertOk()->assertJson(['missed' => 26])->assertJsonCount(27, 'days');
        $this->assertSame(['date' => '2026-12-25', 'staff' => 2, 'marked' => 1], $r->json('days.24'));

        $this->putJson('/api/v1/attendance', ['staff_id' => $a->id, 'date' => '2026-12-10', 'status' => 'H'])->assertOk();
        $this->getJson('/api/v1/attendance/month?month=2026-12')->assertJson(['missed' => 25]);
        $this->putJson('/api/v1/attendance', ['staff_id' => $a->id, 'date' => '2026-12-28', 'status' => 'P'])->assertJsonValidationErrors('date');
        $this->getJson('/api/v1/attendance/month?month=2027-01')->assertOk()->assertJsonCount(0, 'days');
    }

    public function test_meta_lists_new_features(): void
    {
        $this->getJson('/api/v1/meta')->assertJson(['api' => ['khata' => true, 'revenue' => true, 'attendance_month' => true]]);
    }
}
