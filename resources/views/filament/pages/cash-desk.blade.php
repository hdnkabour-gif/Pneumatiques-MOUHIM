@php $s = $this->summary(); $day = $this->day(); $expenses = $this->expenses(); $continuous = $this->continuityEnabled(); $review = $continuous ? $this->review() : null; @endphp
<x-filament-panels::page>
<style>
    .cd { display: grid; gap: 12px; }
    .cd-grid { display: grid; gap: 10px; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
    .cd-box { border: 1px solid var(--gray-200); border-radius: 12px; padding: 12px; background: #fff; }
    .dark .cd-box { background: var(--gray-900); border-color: var(--gray-700); }
    .cd-box small { color: var(--gray-500); display: block; }
    .cd-box b { font-size: 1.25rem; }
    .cd-main b { font-size: 1.8rem; }
    .cd-row { display: flex; justify-content: space-between; gap: 8px; padding: 8px 0; border-top: 1px solid var(--gray-100); flex-wrap: wrap; }
    .cd select { padding: 10px; border-radius: 10px; border: 1px solid var(--gray-300); background: transparent; color: inherit; }
</style>
<div class="cd">
    @if ($this->sites()->count() > 1)
        <select wire:model.live="siteId">@foreach ($this->sites() as $site)<option value="{{ $site->id }}">{{ $site->name }}</option>@endforeach</select>
    @endif
    @if ($day->isClosed())
        <div class="cd-box" style="border-color: var(--success-400);">🔒 {{ __('cash.closed_by', ['name' => $day->closer?->name, 'time' => $day->closed_at->timezone(config('mouhim.timezone'))->format('H:i')]) }}
            — {{ __('cash.counted') }} {{ $this->money($day->counted_cents) }},
            <b style="color: {{ $day->difference_cents === 0 ? 'var(--success-600)' : 'var(--danger-600)' }}">{{ __('cash.difference') }} {{ $this->money($day->difference_cents) }}</b></div>
    @endif
    @if ($continuous)
        <div class="cd-box">
            <b>{{ __('cash.continuity.title') }}</b>
            <div>{{ __('cash.continuity.'. $review['cadence']) }} — {{ $review['next'] ?? '—' }}</div>
            @if ($review['due'])<div role="status">{{ __('cash.continuity.due') }}</div>@endif
            @if (!$s['opening_known'])<div role="status">{{ __('cash.continuity.unknown') }}</div>@endif
            @if ($review['stale'])<div role="status">{{ __('cash.errors.continuity_stale') }}</div>@endif
            @if ($review['last'])
                <div>{{ __('cash.continuity.last_count') }} {{ $review['last']->business_date }} — {{ $this->money((int) $review['last']->counted_cents) }}</div>
                <div>{{ __('cash.difference') }} {{ $review['last']->difference_cents === null ? '—' : $this->money((int) $review['last']->difference_cents) }} @if($review['adjusted']) — {{ __('cash.continuity.adjusted') }} @endif</div>
            @endif
        </div>
    @endif
    <div class="cd-grid">
        <div class="cd-box cd-main"><small>{{ __($continuous && !$s['opening_known'] ? 'cash.continuity.provisional' : 'cash.expected') }}</small><b>{{ $this->money($s['expected']) }}</b></div>
        <div class="cd-box"><small>{{ __($continuous && $s['opening_source'] === 'carried' ? 'cash.continuity.carried' : 'cash.float') }}</small><b>{{ $continuous && !$s['opening_known'] ? '—' : $this->money($s['float']) }}</b></div>
        <div class="cd-box"><small>{{ __('cash.cash_in') }}</small><b style="color: var(--success-600)">+{{ $this->money($s['cash_in']) }}</b></div>
        <div class="cd-box"><small>{{ __('cash.refunds') }}</small><b>−{{ $this->money($s['refunds']) }}</b></div>
        <div class="cd-box"><small>{{ __('cash.expenses') }}</small><b>−{{ $this->money($s['expenses']) }}</b></div>
        @if($continuous)<div class="cd-box"><small>{{ __('cash.continuity.adjustments') }}</small><b>{{ $this->money($s['adjustments']) }}</b></div>@endif
        <div class="cd-box"><small>{{ __('cash.card_cheque') }}</small><b>{{ $this->money($s['card'] + $s['cheque']) }}</b></div>
    </div>
    <div class="cd-box">
        <b style="font-size: 1rem;">{{ __('cash.today_expenses') }}</b>
        @forelse ($expenses as $e)
            <div class="cd-row"><span>{{ __('cash.categories.'.$e->category) }} – {{ $e->description }} <small style="display: inline">{{ $e->user?->name }}</small>
                @if ($e->photo)<a href="{{ route('expenses.photo', $e) }}" target="_blank" rel="noopener">📷</a>@endif</span>
                <b style="font-size: 1rem;">{{ $this->money($e->amount_cents) }}</b></div>
        @empty <div class="cd-row"><small>—</small></div> @endforelse
    </div>
</div>
</x-filament-panels::page>
