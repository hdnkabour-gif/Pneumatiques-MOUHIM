<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Filament\Support\Fields;
use App\Filament\Support\PageHub;
use App\Models\Expense;
use App\Models\Site;
use App\Services\Money\CashRegister;
use App\Services\Money\ContinuousCash;
use App\Support\Decimal;
use App\Support\DocumentStorageGuard;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Today's cash of a site (§12): what came in, went out, what should be in the drawer; closing locks the day (D-29). */
class CashDesk extends Page
{
    public const CATEGORIES = ['supplies', 'transport', 'food', 'repairs', 'utilities', 'salary_advance', 'other'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?int $navigationSort = 35;

    protected string $view = 'filament.pages.cash-desk';

    public ?int $siteId = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->canAny([Permission::ExpensesCreate->value, Permission::CashClose->value]) ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('app.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('cash.title');
    }

    public function getTitle(): string
    {
        return __('cash.title');
    }

    public function mount(): void
    {
        $user = auth()->user();
        $this->siteId = $user->default_site_id && $user->canAccessSite($user->default_site_id)
            ? $user->default_site_id : $this->sites()->first()?->id;
    }

    public function updatedSiteId(): void
    {
        abort_unless($this->siteId && auth()->user()->canAccessSite($this->siteId), 403);
    }

    public function sites(): Collection
    {
        return Site::query()->visibleTo(auth()->user())->where('is_active', true)->orderBy('code')->get();
    }

    public function site(): Site
    {
        abort_unless($this->siteId && auth()->user()->canAccessSite($this->siteId), 403);

        return Site::query()->findOrFail($this->siteId);
    }

    public function summary(): array
    {
        return app(CashRegister::class)->summary($this->site());
    }

    public function day()
    {
        return app(CashRegister::class)->day($this->site());
    }

    public function continuityEnabled(): bool
    {
        return app(ContinuousCash::class)->enabled($this->site()->id, app(CashRegister::class)->today()->toDateString());
    }

    public function review(): array
    {
        return app(ContinuousCash::class)->review($this->site(), app(CashRegister::class)->today());
    }

    public function expenses(): Collection
    {
        return Expense::query()->with('user')->where('site_id', $this->siteId)
            ->where('business_date', app(CashRegister::class)->today()->toDateString())->latest()->get();
    }

    public function money(?int $cents): string
    {
        return Money::format($cents);
    }

    protected function getHeaderActions(): array
    {
        $run = function (callable $callback, string $done) {
            try {
                $callback();
                Notification::make()->success()->title($done)->send();
            } catch (BusinessRuleException $e) {
                Notification::make()->danger()->title($e->getMessage())->send();
            }
        };

        return [...PageHub::actions(static::class),
            Action::make('expense')->label(__('cash.expense'))->icon(Heroicon::OutlinedCamera)
                ->visible(fn () => auth()->user()->can(Permission::ExpensesCreate->value))
                ->schema([
                    Fields::money('amount_cents', __('money.amount'))->required(),
                    Select::make('category')->label(__('cash.category'))->required()->default('other')
                        ->options(collect(self::CATEGORIES)->mapWithKeys(fn ($c) => [$c => __('cash.categories.'.$c)])->all()),
                    TextInput::make('description')->label(__('cash.description'))->required()->maxLength(255),
                    FileUpload::make('photo')->label(__('cash.photo'))->image()->disk('documents')->visibility('private')->directory('expenses')->maxSize(5120)
                        ->visible(fn () => app(DocumentStorageGuard::class)->problem() === null),   // #29: only on durable storage
                    Toggle::make('paid_in_cash')->label(__('cash.paid_in_cash'))->default(true),
                ])
                ->action(fn (array $data) => $run(fn () => app(CashRegister::class)->addExpense($this->site(), $data, auth()->user()), __('cash.saved'))),
            Action::make('float')->label(__('cash.float'))->icon(Heroicon::OutlinedBanknotes)->color('gray')
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && ! $this->continuityEnabled() && ! $this->day()->isClosed())
                ->schema([Fields::money('cents', __('cash.float'))->required()->default(fn () => Decimal::fromCents($this->day()->opening_float_cents))])
                ->action(fn (array $data) => $run(fn () => app(CashRegister::class)->setFloat($this->site(), (int) $data['cents'], auth()->user()), __('cash.saved'))),
            Action::make('close')->label(__('cash.close'))->icon(Heroicon::OutlinedLockClosed)->color('success')
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && ! $this->continuityEnabled() && ! $this->day()->isClosed())
                ->modalDescription(fn () => __('cash.expected').' : '.$this->money($this->summary()['expected']))
                ->schema([
                    Fields::money('counted', __('cash.counted'))->required(),
                    Textarea::make('notes')->label(__('cash.notes')),
                ])
                ->action(fn (array $data) => $run(fn () => app(CashRegister::class)->close($this->site(), (int) $data['counted'], $data['notes'] ?? null, auth()->user()), __('cash.closed'))),
            Action::make('continuity')->label(__('cash.continuity.settings'))->icon(Heroicon::OutlinedCog6Tooth)
                ->visible(fn () => auth()->user()->can(Permission::SettingsManage->value) && ! $this->day()->isClosed())
                ->modalDescription(__('cash.continuity.settings_hint'))
                ->schema([Select::make('cadence')->label(__('cash.continuity.cadence'))->required()
                    ->options(collect(ContinuousCash::CADENCES)->mapWithKeys(fn ($c) => [$c => __('cash.continuity.'.$c)])->all())
                    ->default(fn () => $this->review()['cadence'])])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->configure($this->site(), $data['cadence'], auth()->user()), __('cash.saved'))),
            Action::make('initialOpening')->label(__('cash.continuity.initial'))->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && $this->continuityEnabled() && $this->summary()['opening_known'] === false && $this->review()['counted_today'] === false)
                ->modalDescription(__('cash.continuity.initial_hint'))
                ->schema([Fields::money('amount', __('cash.float'))->required(), Textarea::make('reason')->label(__('sales.fields.reason'))->required()->maxLength(500)])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->initialize($this->site(), (int) $data['amount'], $data['reason'], auth()->user()), __('cash.saved'))),
            Action::make('physicalCount')->label(__('cash.continuity.count'))->icon(Heroicon::OutlinedCalculator)->color('success')
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && $this->continuityEnabled() && $this->review()['counted_today'] === false)
                ->modalDescription(fn () => $this->summary()['opening_known'] ? __('cash.expected').' : '.$this->money($this->summary()['expected']) : __('cash.continuity.unknown'))
                ->schema([Fields::money('counted', __('cash.counted'))->required(), Textarea::make('reason')->label(__('cash.notes'))->maxLength(500)])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->count($this->site(), (int) $data['counted'], $data['reason'] ?? null, auth()->user()), __('cash.saved'))),
            Action::make('physicalRecount')->label(__('cash.continuity.recount'))->icon(Heroicon::OutlinedCalculator)
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && $this->continuityEnabled() && $this->review()['counted_today'])
                ->modalDescription(__('cash.continuity.recount_hint'))
                ->schema([
                    Hidden::make('request_id')->default(fn () => (string) Str::uuid()),
                    Hidden::make('supersedes_id')->default(fn () => $this->review()['last']?->id),
                    Hidden::make('observed_revision')->default(fn () => $this->summary()['ledger_revision']),
                    Fields::money('counted', __('cash.counted'))->required(),
                    Textarea::make('reason')->label(__('sales.fields.reason'))->required()->minLength(3)->maxLength(500),
                ])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->recount($this->site(), (int) $data['counted'], $data['reason'], auth()->user(), (string) $data['observed_revision'], (int) $data['supersedes_id'], (string) $data['request_id']), __('cash.saved'))),
            Action::make('cashAdjustment')->label(__('cash.continuity.adjustments'))->icon(Heroicon::OutlinedArrowsRightLeft)
                ->visible(fn () => auth()->user()->can(Permission::CashClose->value) && $this->continuityEnabled() && $this->summary()['opening_known'])
                ->schema([
                    Hidden::make('request_id')->default(fn () => (string) Str::uuid()),
                    Select::make('kind')->label(__('cash.category'))->options(['deposit' => __('cash.continuity.deposit'), 'withdrawal' => __('cash.continuity.withdrawal')])->required(),
                    Fields::money('amount', __('money.amount'))->required(),
                    Textarea::make('reason')->label(__('sales.fields.reason'))->required()->maxLength(500),
                ])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->adjust($this->site(), $data['request_id'], $data['kind'], $data['kind'] === 'withdrawal' ? 0 - (int) $data['amount'] : (int) $data['amount'], $data['reason'], null, auth()->user()), __('cash.saved'))),
            Action::make('settleVariance')->label(__('cash.continuity.settle'))->icon(Heroicon::OutlinedCalculator)
                ->visible(function () {
                    if (! auth()->user()->can(Permission::CashClose->value) || ! $this->continuityEnabled()) {
                        return false;
                    }
                    $r = $this->review();

                    return $r['last'] && $r['last']->difference_cents !== null && (int) $r['last']->difference_cents !== 0 && $r['adjusted'] === false && ! $r['stale'];
                })
                ->schema([
                    Hidden::make('request_id')->default(fn () => (string) Str::uuid()),
                    Hidden::make('count_id')->default(fn () => $this->review()['last']?->id),
                    Hidden::make('signed')->default(fn () => $this->review()['last']?->difference_cents),
                    Textarea::make('reason')->label(__('sales.fields.reason'))->required()->maxLength(500),
                ])
                ->action(fn (array $data) => $run(fn () => app(ContinuousCash::class)->adjust($this->site(), $data['request_id'], 'variance', (int) $data['signed'], $data['reason'], (int) $data['count_id'], auth()->user()), __('cash.saved'))),
            Action::make('reopen')->label(__('cash.reopen'))->icon(Heroicon::OutlinedLockOpen)->color('warning')
                ->visible(fn () => auth()->user()->can(Permission::ApprovalsDecide->value) && ! $this->continuityEnabled() && $this->day()->isClosed())
                ->schema([TextInput::make('reason')->label(__('sales.fields.reason'))->required()])
                ->action(fn (array $data) => $run(fn () => app(CashRegister::class)->reopen($this->site(), $data['reason'], auth()->user()), __('cash.saved'))),
        ];
    }
}
