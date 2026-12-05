<?php

use App\Actions\Money\CustomerAccountActions;
use App\Actions\Sales\ConfirmSaleAction;
use App\Actions\Sales\CreateCreditNoteAction;
use App\Actions\Sales\SaveSaleDraftAction;
use App\Enums\RefundMethod;
use App\Enums\RoleName;
use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\CashDesk;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Services\Money\CashRegister;
use App\Services\Money\ContinuousCash;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->cash = app(CashRegister::class);
    $this->continuous = app(ContinuousCash::class);
    $this->owner = owner();
    $this->manager = userWithRole(RoleName::SiteManager, 'M01');
    $this->seller = userWithRole(RoleName::Seller, 'M01');
    $this->product = Product::factory()->create(['price_retail_cents' => 50000]);
    app(StockService::class)->receive($this->product, site('M01'), 30, 20000);
    $this->sell = function (?Customer $customer = null, int $amount = 50000) {
        $draft = app(SaveSaleDraftAction::class)->execute(['site_id' => site('M01')->id,
            'customer_id' => $customer?->id, 'lines' => [['product_id' => $this->product->id, 'quantity' => 1]]], $this->seller);

        return app(ConfirmSaleAction::class)->execute($draft, $amount ? [['method' => 'cash', 'amount_cents' => $amount]] : [], $this->seller)->fresh('lines');
    };
});

it('keeps cash sales and receipts running without manager or initial count and carries across skipped days', function () {
    $this->continuous->configure(site('M01'), 'weekly', $this->owner);
    $day = $this->cash->today();
    expect($this->cash->summary(site('M01')))->toMatchArray(['opening_known' => false, 'expected' => 0]);
    $first = ($this->sell)();
    expect($this->cash->summary(site('M01')))->toMatchArray(['opening_known' => false, 'cash_in' => 50000, 'expected' => 50000]);
    $this->continuous->initialize(site('M01'), 20000, 'Confirmed starting day cash', $this->manager);
    ($this->sell)();
    app(CreateCreditNoteAction::class)->request($first, [$first->lines->first()->id => ['quantity' => 1, 'restock' => true]], RefundMethod::Cash, 'TEST return', $this->owner);
    expect($this->cash->summary(site('M01')))->toMatchArray(['opening_known' => true, 'float' => 20000, 'cash_in' => 100000, 'refunds' => 50000, 'expected' => 70000]);
    $this->continuous->count(site('M01'), 68000, 'TEST difference', $this->manager);
    $count = $this->continuous->review(site('M01'), $day)['last'];
    expect((int) $count->difference_cents)->toBe(-2000)->and($this->cash->day(site('M01'))->isClosed())->toBeFalse();
    $id = (string) Str::uuid();
    $this->continuous->adjust(site('M01'), $id, 'variance', -2000, 'TEST approved shortage', (int) $count->id, $this->manager);
    $this->continuous->adjust(site('M01'), $id, 'variance', -2000, 'TEST approved shortage', (int) $count->id, $this->manager);
    expect(DB::table('cash_continuity_adjustments')->count())->toBe(1);
    expect(fn () => $this->continuous->adjust(site('M01'), (string) Str::uuid(), 'variance', -2000, 'TEST duplicate', (int) $count->id, $this->manager))->toThrow(BusinessRuleException::class);
    // Count is not a hard close: expense and ordinary sale afterwards remain permitted.
    $this->cash->addExpense(site('M01'), ['category' => 'other', 'amount_cents' => 500, 'description' => 'TEST after count'], $this->seller);
    expect($this->cash->summary(site('M01'))['expected'])->toBe(67500);
    $this->travelTo($day->addDays(9)->addHours(12));
    try {
        expect($this->cash->summary(site('M01')))->toMatchArray(['opening_known' => true, 'opening_source' => 'carried', 'float' => 67500, 'expected' => 67500]);
        expect($this->continuous->review(site('M01'), $this->cash->today())['due'])->toBeTrue();
        $customer = Customer::factory()->company()->create();
        ($this->sell)($customer, 0);
        app(CustomerAccountActions::class)->receive($customer, site('M01'), ['method' => 'cash', 'amount_cents' => 20000], $this->seller);
        ($this->sell)();
        expect($this->cash->summary(site('M01')))->toMatchArray(['float' => 67500, 'cash_in' => 70000, 'expected' => 137500]);
        expect($this->cash->summary(site('M02'))['expected'])->toBe(0);
        $before = Payment::query()->count();
        $this->cash->summary(site('M01'));
        $this->cash->summary(site('M01'));
        expect(Payment::query()->count())->toBe($before)->and(DB::table('cash_continuity_openings')->count())->toBe(1);
    } finally {
        $this->travelBack();
    }
});

it('separates cadence, count and physical adjustments from sales and enforces scoped permissions', function () {
    expect(fn () => $this->continuous->configure(site('M01'), 'daily', $this->seller))->toThrow(BusinessRuleException::class);
    $this->continuous->configure(site('M01'), 'daily', $this->owner);
    $this->continuous->initialize(site('M01'), 0, 'TEST counted zero', $this->manager);
    expect(fn () => $this->continuous->initialize(site('M01'), 1, 'TEST repeat', $this->manager))->toThrow(BusinessRuleException::class);
    expect(fn () => $this->continuous->count(site('M01'), 100, 'TEST seller', $this->seller))->toThrow(BusinessRuleException::class);
    expect(fn () => $this->continuous->initialize(site('M02'), 1, 'TEST other site', $this->manager))->toThrow(BusinessRuleException::class);
    foreach (ContinuousCash::CADENCES as $cadence) {
        $this->continuous->configure(site('M01'), $cadence, $this->owner);
        $review = $this->continuous->review(site('M01'), $this->cash->today());
        expect($review['cadence'])->toBe($cadence);
        if ($cadence === 'manual') {
            expect($review['next'])->toBeNull()->and($review['due'])->toBeFalse();
        }
    }
    $this->continuous->adjust(site('M01'), (string) Str::uuid(), 'deposit', 20000, 'TEST cash contribution', null, $this->manager);
    $this->continuous->adjust(site('M01'), (string) Str::uuid(), 'withdrawal', -5000, 'TEST withdrawal', null, $this->manager);
    expect($this->cash->summary(site('M01')))->toMatchArray(['float' => 0, 'cash_in' => 0, 'adjustments' => 15000, 'expected' => 15000]);
    expect(Payment::query()->count())->toBe(0);
    expect(fn () => $this->continuous->count(site('M01'), 14000, null, $this->manager))->toThrow(BusinessRuleException::class);
    $this->continuous->count(site('M01'), 15000, null, $this->manager);
    expect(fn () => $this->continuous->count(site('M01'), 15000, null, $this->manager))->toThrow(BusinessRuleException::class);
    expect(fn () => $this->cash->close(site('M01'), 15000, 'TEST hard close', $this->manager))->toThrow(BusinessRuleException::class);
    expect(fn () => $this->cash->setFloat(site('M01'), 15000, $this->manager))->toThrow(BusinessRuleException::class);
    expect($this->cash->day(site('M01'))->isClosed())->toBeFalse();
    expect(Activity::query()->where('event', 'cash_continuity_adjustment')->count())->toBe(2);
});

it('renders continuous cash and submits a physical count from the manager page without locking sales', function () {
    $this->continuous->configure(site('M01'), 'monthly', $this->owner);
    $this->continuous->initialize(site('M01'), 20000, 'TEST opening', $this->manager);
    $this->manager->update(['default_site_id' => site('M01')->id]);
    $this->actingAs($this->manager);
    Livewire::test(CashDesk::class)->assertSee(__('cash.continuity.title'))
        ->callAction('physicalCount', ['counted' => '200,00'])->assertHasNoActionErrors();
    expect((int) $this->continuous->review(site('M01'), $this->cash->today())['last']->counted_cents)->toBe(20000);
    expect($this->cash->day(site('M01'))->isClosed())->toBeFalse();
    ($this->sell)();
    expect($this->cash->summary(site('M01'))['expected'])->toBe(70000);
});

it('records an actual count with unknown balance without inventing an expected amount', function () {
    $this->continuous->configure(site('M01'), 'manual', $this->owner);
    ($this->sell)();
    $this->continuous->count(site('M01'), 50000, 'Initial amount not established', $this->manager);
    $last = $this->continuous->review(site('M01'), $this->cash->today())['last'];
    expect($last->expected_cents)->toBeNull()->and($last->difference_cents)->toBeNull();
    ($this->sell)();
    expect($this->cash->summary(site('M01')))->toMatchArray(['opening_known' => false, 'expected' => 100000]);
});

it('AUDIT final cash constraints reject invalid direct writes and preserve valid rows', function () {
    $siteId = site('M01')->id;
    $date = $this->cash->today()->toDateString();
    $base = ['site_id' => $siteId, 'business_date' => $date, 'user_id' => $this->manager->id, 'created_at' => now()];
    $this->continuous->configure(site('M01'), 'weekly', $this->owner);
    $this->continuous->initialize(site('M01'), 20000, 'TEST initial', $this->manager);
    $this->continuous->count(site('M01'), 20000, null, $this->manager);
    $count = DB::table('cash_continuity_counts')->first();
    $invalid = [
        ['cash_continuity_policies', $base + ['cadence' => 'invalid']],
        ['cash_continuity_openings', array_replace($base, ['site_id' => site('M02')->id, 'amount_cents' => -1, 'reason' => 'TEST'])],
        ['cash_continuity_counts', array_replace($base, ['site_id' => site('M02')->id, 'expected_cents' => 100, 'counted_cents' => 90, 'difference_cents' => 10])],
        ['cash_continuity_counts', array_replace($base, ['site_id' => site('M02')->id, 'expected_cents' => null, 'counted_cents' => 90, 'difference_cents' => 0])],
        ['cash_continuity_counts', array_replace($base, ['site_id' => site('M02')->id, 'expected_cents' => 0, 'counted_cents' => -1, 'difference_cents' => -1])],
        ['cash_continuity_adjustments', $base + ['id' => (string) Str::uuid(), 'kind' => 'deposit', 'signed_cents' => -100, 'reason' => 'TEST']],
        ['cash_continuity_adjustments', $base + ['id' => (string) Str::uuid(), 'kind' => 'withdrawal', 'signed_cents' => 100, 'reason' => 'TEST']],
        ['cash_continuity_adjustments', $base + ['id' => (string) Str::uuid(), 'kind' => 'variance', 'signed_cents' => 100, 'reason' => 'TEST']],
        ['cash_continuity_adjustments', $base + ['id' => (string) Str::uuid(), 'kind' => 'deposit', 'signed_cents' => 10000000001, 'reason' => 'TEST']],
    ];
    foreach ($invalid as [$table, $row]) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->insert($row)))->toThrow(\Illuminate\Database\QueryException::class);
    }
    foreach (['cash_continuity_openings', 'cash_continuity_counts', 'cash_continuity_policies'] as $table) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->delete()))->toThrow(\Illuminate\Database\QueryException::class, 'append-only');
        expect(fn () => DB::transaction(fn () => DB::statement("TRUNCATE TABLE {$table} CASCADE")))->toThrow(\Illuminate\Database\QueryException::class, 'append-only');
    }
    expect(DB::table('cash_continuity_counts')->count())->toBe(1);
    expect((int) $count->counted_cents)->toBe(20000);
    expect($this->cash->summary(site('M01'))['expected'])->toBe(20000);
});

it('BOUNDARY count discrepancy cannot be adjusted after new sale but commerce remains open', function () {
    $site = site('M01');
    $this->continuous->configure($site, 'manual', $this->owner);
    $this->continuous->initialize($site, 20000, 'TEST opening', $this->manager);
    $this->continuous->count($site, 19000, 'TEST shortage', $this->manager);
    $count = $this->continuous->review($site, $this->cash->today())['last'];
    ($this->sell)();
    expect($this->cash->summary($site)['expected'])->toBe(70000);
    expect(fn () => $this->continuous->adjust($site, (string) Str::uuid(), 'variance', -1000, 'TEST shortage correction', (int) $count->id, $this->manager))->toThrow(BusinessRuleException::class);
    expect(fn () => $this->continuous->count($site, 69000, 'TEST recount', $this->manager))->toThrow(BusinessRuleException::class);
    expect(DB::table('cash_continuity_adjustments')->count())->toBe(0);
    expect($this->cash->day($site)->isClosed())->toBeFalse();
    ($this->sell)();
    expect($this->cash->summary($site)['expected'])->toBe(120000);
    $this->travelTo($this->cash->today()->addDay()->addHours(12));
    try {
        $this->continuous->count($site, 119000, 'TEST next-day recount', $this->manager);
        $new = $this->continuous->review($site, $this->cash->today())['last'];
        $this->continuous->adjust($site, (string) Str::uuid(), 'variance', -1000, 'TEST approved shortage', (int) $new->id, $this->manager);
        expect($this->cash->summary($site)['expected'])->toBe(119000);
        expect(DB::table('cash_continuity_counts')->count())->toBe(2);
        expect(DB::table('cash_continuity_adjustments')->count())->toBe(1);
    } finally {
        $this->travelBack();
    }
});
