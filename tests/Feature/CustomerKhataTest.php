<?php

namespace Tests\Feature;

use App\Livewire\Khata\Index;
use App\Livewire\Khata\Share;
use App\Livewire\Khata\Show;
use App\Livewire\Sales\Customers;
use App\Livewire\Sales\Pos;
use App\Models\CashCollection;
use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Item;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\Billing;
use App\Services\DaySales;
use App\Services\Khata;
use App\Services\SalesReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerKhataTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Customer $ramesh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->ramesh = Customer::create(['name' => 'Ramesh Das', 'mobile' => '9000000001']);
    }

    private function advanced(): Item
    {
        Setting::put('app_mode', 'advanced');

        return Item::create(['name' => 'Cake', 'price' => 500, 'unit' => 'pcs', 'gst_rate' => 0]);
    }

    public function test_give_and_get_changes_balance_and_offers_messages(): void
    {
        $page = Livewire::actingAs($this->owner)->test(Show::class, ['customer' => $this->ramesh])
            ->call('open', 'credit')->set('amount', '1250')->set('note', '2 kg cake')->call('save')->assertHasNoErrors()
            ->assertSee('1,250 credit')->assertSee('https://wa.me/919000000001', false)->assertSee('sms:+919000000001?body=', false);
        $this->assertSame(1250.0, Khata::balance($this->ramesh));

        $page->call('cancel')->call('open', 'payment')->assertSet('amount', '1250') // full balance offered
            ->set('amount', '1000')->set('mode', 'upi')->call('save')->assertHasNoErrors();
        $this->assertSame(250.0, Khata::balance($this->ramesh));

        $page->call('open', 'credit')->set('amount', '0')->call('save')->assertHasErrors('amount');
        $page->set('amount', '10')->set('date', today()->addDay()->toDateString())->call('save')->assertHasErrors('date');
    }

    public function test_message_text_and_link(): void
    {
        Setting::put('business_name', 'Maa Tara Cakes');
        $e = Khata::credit($this->ramesh, 450, $this->owner);
        $msg = Khata::message('credit', $this->ramesh, $e);
        $this->assertStringContainsString('Namaste Ramesh Das ji', $msg);
        $this->assertStringContainsString('₹450 credit added at Maa Tara Cakes', $msg);
        $this->assertStringContainsString('/k/'.$this->ramesh->fresh()->share_token, $msg);
        $this->assertStringContainsString(rawurlencode('Rs.450'), Khata::smsUrl($this->ramesh, $msg));

        $this->ramesh->forceFill(['share_enabled' => false])->save();
        $off = Khata::message('credit', $this->ramesh, $e);
        $this->assertStringNotContainsString('/k/', $off);
        $this->assertStringNotContainsString('{', $off);

        Setting::put('khata_msg_reminder', 'नमस्ते {name}, बाकी {balance}');
        $this->assertSame('नमस्ते Ramesh Das, बाकी ₹450', Khata::message('reminder', $this->ramesh));
    }

    public function test_received_money_counts_once_in_cash_collection(): void
    {
        // Simple mode: the owner types the drawer total, so khata money is not added on top.
        Khata::credit($this->ramesh, 500, $this->owner);
        Khata::payment($this->ramesh, 100, 'cash', $this->owner);
        $this->assertNull(CashCollection::first());

        $this->advanced();
        $p = Khata::payment($this->ramesh, 200, 'upi', $this->owner);
        $c = CashCollection::first();
        $this->assertSame([0.0, 200.0], [(float) $c->cash, (float) $c->upi]); // credit itself is not a sale
        $this->assertSame(200.0, DaySales::pos($c)['upi']);

        Khata::delete($p);
        $this->assertNull(CashCollection::first());
        $this->assertSame(400.0, Khata::balance($this->ramesh));
    }

    public function test_bill_part_paid_part_credit_and_cancel(): void
    {
        $item = $this->advanced();
        $cart = [['item_id' => $item->id, 'qty' => 2]];
        $o = Billing::save($cart, ['customer_mobile' => '9000000001', 'credit' => 700, 'credit_due' => today()->addWeek()->toDateString()], [['mode' => 'cash', 'amount' => 300]], $this->owner);

        $this->assertSame(['completed', 'Part credit', 0.0], [$o->status, $o->statusLabel(), $o->balance()]);
        $this->assertSame(700.0, Khata::balance($this->ramesh));
        $this->assertSame(300.0, (float) CashCollection::first()->cash);

        $r = SalesReports::dayEnd(today()->toDateString());
        $this->assertSame(300.0, collect($r['kpis'])->firstWhere(0, 'Collected today')[1]);
        $this->assertContains('Credit given today (not collected yet)', array_column($r['sections'], 'title'));

        $e = CustomerEntry::first();
        try {
            Khata::delete($e);
            $this->fail('bill credit must not be deletable by hand');
        } catch (ValidationException) {
        }
        Khata::payment($this->ramesh, 200, 'cash', $this->owner);
        $this->assertSame(500.0, (float) CashCollection::first()->cash);

        // Cancel: the bill's cash and credit go; the ₹200 the customer paid stays as an advance.
        Billing::cancel($o, 'wrong bill', $this->owner);
        $this->assertSame(-200.0, Khata::balance($this->ramesh));
        $this->assertSame(200.0, (float) CashCollection::first()->cash);
    }

    public function test_credit_needs_customer_right_total_and_permission(): void
    {
        $item = $this->advanced();
        $cart = [['item_id' => $item->id, 'qty' => 1]];
        $fails = function (array $opts, array $pays, User $by, string $key) use ($cart) {
            try {
                Billing::save($cart, $opts, $pays, $by);
                $this->fail('expected '.$key);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        };
        $fails(['credit' => 500], [], $this->owner, 'credit');
        $fails(['credit' => 500, 'customer_mobile' => '9111111111'], [], $this->owner, 'credit'); // new customer without a name
        $fails(['credit' => 400, 'customer_mobile' => '9000000001'], [], $this->owner, 'payments');
        $cashier = User::factory()->create(['role' => 'cashier']);
        Setting::put('khata_cashier_credit', '0');
        $fails(['credit' => 500, 'customer_mobile' => '9000000001'], [], $cashier, 'credit');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, CustomerEntry::count());
    }

    public function test_pos_puts_bill_on_khata(): void
    {
        $item = $this->advanced();
        Livewire::actingAs($this->owner)->test(Pos::class)->call('add', $item->id)->call('openPay')
            ->call('payCredit')->assertSet('credit', '500')
            ->call('complete')->assertHasErrors('credit')->assertSet('showPay', true)
            ->set('customer_mobile', '9222222222')->set('customer_name', 'Sita')->call('complete')->assertHasNoErrors()
            ->assertSee('on khata')->assertSee('sms:+919222222222', false);
        $this->assertSame(500.0, Khata::balance(Customer::where('mobile', '9222222222')->first()));
        $this->get(route('orders'))->assertSee('Credit');
        $this->get(route('orders.show', Order::first()))->assertOk()->assertSee('On khata');
        $this->get(route('orders.print', Order::first()))->assertOk()->assertSee('On khata');
    }

    public function test_due_dates_settle_oldest_first(): void
    {
        Khata::credit($this->ramesh, 100, $this->owner, ['date' => today()->subDays(20)->toDateString(), 'due_date' => today()->subDays(10)->toDateString()]);
        Khata::credit($this->ramesh, 100, $this->owner, ['date' => today()->subDays(5)->toDateString(), 'due_date' => today()->addDays(5)->toDateString()]);
        $page = fn () => Livewire::actingAs($this->owner)->test(Index::class)->set('show', 'late');
        $page()->assertSee('Ramesh Das')->assertSee('Late since');
        Khata::payment($this->ramesh, 100, 'cash', $this->owner);
        $page()->assertDontSee('Ramesh Das');
        $this->assertTrue(Khata::nextDue($this->ramesh->entries)->isSameDay(today()->addDays(5)));
    }

    public function test_public_page_shows_only_this_customer(): void
    {
        Setting::put('khata_upi_id', 'shop@bank');
        $sita = Customer::create(['name' => 'Sita Patra', 'mobile' => '9333333333', 'address' => 'Secret Lane']);
        Khata::credit($sita, 999, $this->owner);
        Khata::credit($this->ramesh, 450, $this->owner, ['note' => 'pastries']);
        $url = Khata::shareUrl($this->ramesh);

        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag')->assertSee('Ramesh Das')->assertSee('₹450')->assertSee('pastries')
            ->assertSee('<svg', false)->assertSee('upi://pay?pa=shop%40bank', false)->assertSee('am=450.00', false)
            ->assertDontSee('Sita')->assertDontSee('999')->assertDontSee('9000000001')->assertDontSee($this->owner->name);
        $this->get($url.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/k/'.str_repeat('x', 32))->assertNotFound();

        // new link and switch-off both kill the old one
        Livewire::actingAs($this->owner)->test(Show::class, ['customer' => $this->ramesh->fresh()])->call('newLink');
        $this->get($url)->assertNotFound();
        $url = Khata::shareUrl($this->ramesh->refresh());
        $this->get($url)->assertOk();
        Livewire::actingAs($this->owner)->test(Show::class, ['customer' => $this->ramesh])->call('toggleShare');
        $this->get($url)->assertNotFound();
        $this->get($url.'/pdf')->assertNotFound();
    }

    public function test_pin_guards_page_and_pdf(): void
    {
        Khata::credit($this->ramesh, 450, $this->owner);
        $url = Khata::shareUrl($this->ramesh);
        $this->ramesh->forceFill(['share_pin' => Hash::make('4321')])->save();
        $this->get($url)->assertOk()->assertSee('PIN')->assertDontSee('₹450')->assertDontSee('Ramesh');
        $this->get($url.'/pdf')->assertRedirect($url);

        $t = Livewire::test(Share::class, ['token' => $this->ramesh->share_token]);
        for ($i = 0; $i < 5; $i++) {
            $t->set('pin', '1111')->call('unlock')->assertHasErrors('pin');
        }
        $t->set('pin', '4321')->call('unlock')->assertSee('Too many tries')->assertDontSee('₹450');
        $this->travel(11)->minutes();
        $t->set('pin', '4321')->call('unlock')->assertHasNoErrors()->assertSee('₹450');
    }

    public function test_access_and_deletes(): void
    {
        Storage::fake('local');
        $manager = User::factory()->create(['role' => 'manager']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $e = Khata::credit($this->ramesh, 100, $this->owner, ['photo' => UploadedFile::fake()->image('bill.jpg')]);
        $this->get('/khata')->assertRedirect(route('login'));
        $this->get(route('khata.photo', $e))->assertRedirect(route('login'));
        foreach (['/khata', '/khata/'.$this->ramesh->id, '/khata/'.$this->ramesh->id.'/pdf', route('khata.photo', $e)] as $u) {
            $this->actingAs($cashier)->get($u)->assertForbidden();
            $this->actingAs($manager)->get($u)->assertOk();
        }
        Livewire::actingAs($manager)->test(Show::class, ['customer' => $this->ramesh])->call('confirmDelete', $e->id)->assertForbidden();
        Livewire::actingAs($manager)->test(Index::class)->call('openSettings')->assertForbidden();

        // a customer with khata can't be deleted; someone else's entry can't be reached from this page
        $this->advanced();
        Livewire::actingAs($this->owner)->test(Customers::class)->call('confirmDelete', $this->ramesh->id)->assertSet('confirmingDelete', null);
        $path = $e->photo_path;
        Livewire::actingAs($this->owner)->test(Show::class, ['customer' => $this->ramesh])->call('confirmDelete', $e->id)->call('delete');
        $this->assertSame(0, CustomerEntry::count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_settings_and_add_customer(): void
    {
        $t = Livewire::actingAs($this->owner)->test(Index::class)->call('openSettings')->set('s.upi_id', 'not a upi')->call('saveSettings')->assertHasErrors('s.upi_id')
            ->set('s.upi_id', 'shop.name@okaxis')->set('s.credit', '')->call('saveSettings')->assertHasNoErrors();
        $this->assertSame('shop.name@okaxis', Setting::get('khata_upi_id'));
        $this->assertSame(Khata::TEMPLATES['credit'], Khata::template('credit'));
        $t->call('add')->set('name', 'Someone')->set('mobile', '9000000001')->call('saveCustomer')->assertRedirect(route('khata.show', $this->ramesh));
        $this->assertSame(1, Customer::count());
    }
}
