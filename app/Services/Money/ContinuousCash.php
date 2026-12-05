<?php

namespace App\Services\Money;

use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Physical cash continuity is separate from invoices, receivables and legacy hard closure.
 * No scheduled job, manager presence or daily opening is needed for ordinary transactions.
 */
class ContinuousCash
{
    public const CADENCES = ['daily', 'weekly', 'monthly', 'manual'];

    public function enabled(int $siteId, string $date): bool
    {
        return DB::table('cash_continuity_policies')->where('site_id', $siteId)->where('business_date', '<=', $date)->exists();
    }

    private function authorize(User $user, Site $site, Permission $permission): void
    {
        if (! $user->can($permission->value) || ! $user->canAccessSite($site)) {
            throw BusinessRuleException::make('app.errors.forbidden');
        }
    }

    private function log(Site $site, User $user, string $event, array $properties): void
    {
        activity('cash')->causedBy($user)->performedOn($site)->event($event)
            ->withProperties($properties)->tap(fn ($a) => $a->site_id = $site->id)->log($event);
    }

    private function lock(Site $site): string
    {
        // Same exclusive day lock as legacy closure, before any financial row.
        $cash = app(CashRegister::class);
        $date = $cash->today()->toDateString();
        $day = $cash->lockDay($site->id, $date, shared: false);
        if ($day->isClosed() || $cash->today()->toDateString() !== $date) {
            throw BusinessRuleException::make('cash.errors.closed');
        }

        return $date;
    }

    public function configure(Site $site, string $cadence, User $user): void
    {
        $this->authorize($user, $site, Permission::SettingsManage);
        if (! in_array($cadence, self::CADENCES, true)) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
        DB::transaction(function () use ($site, $cadence, $user) {
            $date = $this->lock($site);
            DB::table('cash_continuity_policies')->insert(['site_id' => $site->id, 'business_date' => $date,
                'cadence' => $cadence, 'user_id' => $user->id, 'created_at' => now()]);
            $this->log($site, $user, 'cash_continuity_policy', ['date' => $date, 'cadence' => $cadence]);
        });
    }

    private function requireEnabled(Site $site, string $date): void
    {
        if (! $this->enabled($site->id, $date)) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
    }

    public function initialize(Site $site, int $cents, string $reason, User $user): void
    {
        $this->authorize($user, $site, Permission::CashClose);
        $reason = trim($reason);
        if ($cents < 0 || $cents > 10000000000 || $reason === '' || mb_strlen($reason) > 500) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
        DB::transaction(function () use ($site, $cents, $reason, $user) {
            $date = $this->lock($site);
            $this->requireEnabled($site, $date);
            if (DB::table('cash_continuity_openings')->where('site_id', $site->id)->exists()
                || DB::table('cash_continuity_counts')->where('site_id', $site->id)->where('business_date', $date)->exists()) {
                throw BusinessRuleException::make('cash.errors.continuity_duplicate');
            }
            DB::table('cash_continuity_openings')->insert(['site_id' => $site->id, 'business_date' => $date,
                'amount_cents' => $cents, 'reason' => $reason, 'user_id' => $user->id, 'created_at' => now()]);
            $this->log($site, $user, 'cash_continuity_opening', ['date' => $date, 'amount_cents' => $cents, 'reason' => $reason]);
        });
    }

    public function summary(Site $site, CarbonImmutable $date): array
    {
        // All monetary aggregates in one PostgreSQL statement snapshot. No carry receipt
        // or mutation during a read. Boundaries use the existing business timezone.
        $d = $date->toDateString();
        $from = $date->startOfDay()->utc();
        $to = $date->addDay()->startOfDay()->utc();
        $r = DB::selectOne(<<<'SQL'
            WITH a AS (
                SELECT business_date, amount_cents FROM cash_continuity_openings WHERE site_id=? AND business_date<=?::date
            ), args AS (SELECT ?::bigint AS site, ?::date AS day, ?::timestamp AS start_at, ?::timestamp AS end_at, ?::text AS tz),
            p AS (
                SELECT COALESCE(sum(amount_cents) FILTER (WHERE method='cash' AND received_at>=start_at),0) AS cash_in,
                       COALESCE(sum(amount_cents) FILTER (WHERE method='card' AND received_at>=start_at),0) AS card,
                       COALESCE(sum(amount_cents) FILTER (WHERE method='cheque' AND received_at>=start_at),0) AS cheque,
                       COALESCE(sum(amount_cents) FILTER (WHERE method='cash' AND received_at<start_at),0) AS prior,
                       encode(sha256(convert_to(COALESCE(string_agg(concat_ws(':',id,amount_cents,received_at), '|' ORDER BY id) FILTER (WHERE method='cash'),''),'UTF8')),'hex') AS revision
                FROM payments CROSS JOIN args
                WHERE site_id=site AND status<>'rejected' AND received_at<end_at
                  AND received_at>=COALESCE((SELECT (business_date::timestamp AT TIME ZONE tz) AT TIME ZONE 'UTC' FROM a),start_at)
            ), r AS (
                SELECT COALESCE(sum(total_ttc_cents) FILTER (WHERE confirmed_at>=start_at),0) AS refunds,
                       COALESCE(sum(total_ttc_cents) FILTER (WHERE confirmed_at<start_at),0) AS prior,
                       encode(sha256(convert_to(COALESCE(string_agg(concat_ws(':',id,total_ttc_cents,confirmed_at), '|' ORDER BY id),''),'UTF8')),'hex') AS revision
                FROM sales CROSS JOIN args
                WHERE site_id=site AND kind='credit_note' AND status='confirmed' AND refund_method='cash' AND confirmed_at<end_at
                  AND confirmed_at>=COALESCE((SELECT (business_date::timestamp AT TIME ZONE tz) AT TIME ZONE 'UTC' FROM a),start_at)
            ), e AS (
                SELECT COALESCE(sum(amount_cents) FILTER (WHERE business_date=day),0) AS expenses,
                       COALESCE(sum(amount_cents) FILTER (WHERE business_date<day),0) AS prior,
                       encode(sha256(convert_to(COALESCE(string_agg(concat_ws(':',id,amount_cents,business_date), '|' ORDER BY id),''),'UTF8')),'hex') AS revision
                FROM expenses CROSS JOIN args WHERE site_id=site AND paid_in_cash AND business_date<=day
                  AND business_date>=COALESCE((SELECT business_date FROM a),day)
            ), j AS (
                SELECT COALESCE(sum(signed_cents) FILTER (WHERE business_date=day),0) AS adjustments,
                       COALESCE(sum(signed_cents) FILTER (WHERE business_date<day),0) AS prior,
                       encode(sha256(convert_to(COALESCE(string_agg(concat_ws(':',id,signed_cents,business_date), '|' ORDER BY id),''),'UTF8')),'hex') AS revision
                FROM cash_continuity_adjustments CROSS JOIN args WHERE site_id=site AND business_date<=day
                  AND business_date>=COALESCE((SELECT business_date FROM a),day)
            )
            SELECT p.cash_in,p.card,p.cheque,r.refunds,e.expenses,j.adjustments,
                (SELECT amount_cents FROM a)+p.prior-r.prior-e.prior+j.prior AS opening,
                (SELECT business_date FROM a) AS anchor_date, (SELECT amount_cents FROM a) AS anchor_amount,
                p.revision AS p_revision,r.revision AS r_revision,e.revision AS e_revision,j.revision AS j_revision
            FROM p,r,e,j
            SQL, [$site->id, $d, $site->id, $d, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), config('mouhim.timezone')]);
        $opening = $r->opening === null ? null : (int) $r->opening;
        $net = (int) $r->cash_in - (int) $r->refunds - (int) $r->expenses;
        $adjustments = (int) $r->adjustments;
        // Fingerprint the actual cash rows, not their net. Equal-and-opposite writes
        // or backdated changes within the anchor window still invalidate a count.
        $revision = hash('sha256', json_encode([$site->id, $d, $r->anchor_date, $r->anchor_amount, $r->p_revision, $r->r_revision, $r->e_revision, $r->j_revision], JSON_THROW_ON_ERROR));

        return ['ledger_revision' => $revision, 'float' => $opening ?? 0, 'opening_known' => $opening !== null, 'opening_source' => $opening === null ? 'unknown' : ($r->anchor_date === $d ? 'initial' : 'carried'),
            'cash_in' => (int) $r->cash_in, 'refunds' => (int) $r->refunds, 'expenses' => (int) $r->expenses, 'adjustments' => $adjustments,
            'net_movement' => $net, 'expected' => ($opening ?? 0) + $net + $adjustments,
            'card' => (int) $r->card, 'cheque' => (int) $r->cheque];
    }

    public function review(Site $site, CarbonImmutable $date): array
    {
        $d = $date->toDateString();
        $policy = DB::table('cash_continuity_policies')->where('site_id', $site->id)->where('business_date', '<=', $d)->orderByDesc('id')->first();
        $last = DB::table('cash_continuity_counts')->where('site_id', $site->id)->where('business_date', '<=', $d)->orderByDesc('business_date')->orderByDesc('id')->first();
        $anchor = DB::table('cash_continuity_openings')->where('site_id', $site->id)->where('business_date', '<=', $d)->first();
        $cadence = $policy?->cadence ?? 'daily';
        $since = collect([$last?->business_date, $anchor?->business_date, $policy?->business_date])->filter()->max();
        $basis = $since ? CarbonImmutable::parse($since, config('mouhim.timezone')) : $date;
        $due = match ($cadence) {
            'weekly' => $basis->addWeek(),
            'monthly' => $basis->addMonthNoOverflow(),
            'manual' => null,
            default => $basis->addDay(),
        };

        $adjusted = $last && DB::table('cash_continuity_adjustments')->where('count_id', $last->id)->exists();
        $stale = $last && ! $adjusted && (! $last->ledger_revision || $this->summary($site, CarbonImmutable::parse($last->business_date, config('mouhim.timezone')))['ledger_revision'] !== $last->ledger_revision);

        return ['cadence' => $cadence, 'next' => $due?->toDateString(), 'due' => $due !== null && $d >= $due->toDateString(),
            'last' => $last, 'counted_today' => $last?->business_date === $d, 'adjusted' => $adjusted, 'stale' => $stale];
    }

    public function count(Site $site, int $counted, ?string $reason, User $user, ?string $observedRevision = null): void
    {
        $this->recordCount($site, $counted, $reason, $user, $observedRevision, null, null);
    }

    public function recount(Site $site, int $counted, string $reason, User $user, string $observedRevision, int $supersedesId, string $requestId): void
    {
        if (! Str::isUuid($requestId) || ! preg_match('/^[0-9a-f]{64}$/D', $observedRevision) || $supersedesId < 1 || mb_strlen(trim($reason)) < 3) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
        $this->recordCount($site, $counted, $reason, $user, $observedRevision, $supersedesId, $requestId);
    }

    private function recordCount(Site $site, int $counted, ?string $reason, User $user, ?string $observedRevision, ?int $supersedesId, ?string $requestId): void
    {
        $this->authorize($user, $site, Permission::CashClose);
        $reason = trim($reason ?? '');
        if ($counted < 0 || $counted > 10000000000 || mb_strlen($reason) > 500) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
        DB::transaction(function () use ($site, $counted, $reason, $user, $observedRevision, $supersedesId, $requestId) {
            $date = $this->lock($site);
            $this->requireEnabled($site, $date);
            if ($requestId !== null) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['pneu-cash-recount:'.$requestId]);
                $existing = DB::table('cash_continuity_counts')->where('request_id', $requestId)->first();
                if ($existing) {
                    if ((int) $existing->site_id !== $site->id || (int) $existing->user_id !== $user->id
                        || (int) $existing->counted_cents !== $counted || $existing->reason !== $reason
                        || (int) $existing->supersedes_id !== $supersedesId || $existing->ledger_revision !== $observedRevision) {
                        throw BusinessRuleException::make('cash.errors.continuity_duplicate');
                    }

                    return;
                }
            }
            $last = DB::table('cash_continuity_counts')->where('site_id', $site->id)->where('business_date', $date)->orderByDesc('id')->first();
            if ($supersedesId === null && $last) {
                throw BusinessRuleException::make('cash.errors.continuity_duplicate');
            }
            if ($supersedesId !== null && (! $last || (int) $last->id !== $supersedesId)) {
                throw BusinessRuleException::make('cash.errors.continuity_stale');
            }
            $s = $this->summary($site, CarbonImmutable::parse($date, config('mouhim.timezone')));
            if ($observedRevision !== null && $s['ledger_revision'] !== $observedRevision) {
                throw BusinessRuleException::make('cash.errors.continuity_stale');
            }
            $expected = $s['opening_known'] ? $s['expected'] : null;
            $difference = $expected === null ? null : $counted - $expected;
            if (($difference === null || $difference !== 0) && $reason === '') {
                throw BusinessRuleException::make('approvals.errors.reason_required');
            }
            $id = DB::table('cash_continuity_counts')->insertGetId(['site_id' => $site->id, 'business_date' => $date,
                'expected_cents' => $expected, 'counted_cents' => $counted, 'difference_cents' => $difference,
                'reason' => $reason ?: null, 'user_id' => $user->id, 'created_at' => now(), 'supersedes_id' => $supersedesId,
                'request_id' => $requestId, 'ledger_revision' => $s['ledger_revision']]);
            $this->log($site, $user, 'cash_continuity_count', ['id' => $id, 'date' => $date, 'supersedes_id' => $supersedesId,
                'expected' => $expected, 'counted' => $counted, 'difference' => $difference, 'reason' => $reason]);
        });
    }

    public function adjust(Site $site, string $id, string $kind, int $signed, string $reason, ?int $countId, User $user): void
    {
        $this->authorize($user, $site, Permission::CashClose);
        $reason = trim($reason);
        if (! Str::isUuid($id) || abs($signed) > 10000000000 || $signed === 0 || $reason === '' || mb_strlen($reason) > 500
            || ! in_array($kind, ['deposit', 'withdrawal', 'variance'], true)
            || ($kind === 'variance') !== ($countId !== null)
            || ($kind === 'deposit' && $signed < 0) || ($kind === 'withdrawal' && $signed > 0)) {
            throw BusinessRuleException::make('cash.errors.continuity_invalid');
        }
        DB::transaction(function () use ($site, $id, $kind, $signed, $reason, $countId, $user) {
            $date = $this->lock($site);
            $this->requireEnabled($site, $date);
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['cash-adjustment:'.$id]);
            $old = DB::table('cash_continuity_adjustments')->where('id', $id)->first();
            if ($old) {
                if ((int) $old->site_id !== $site->id || $old->kind !== $kind || (int) $old->signed_cents !== $signed || $old->reason !== $reason || ($old->count_id === null ? null : (int) $old->count_id) !== $countId) {
                    throw BusinessRuleException::make('cash.errors.continuity_duplicate');
                }

                return;
            }
            if (! $this->summary($site, CarbonImmutable::parse($date, config('mouhim.timezone')))['opening_known']) {
                throw BusinessRuleException::make('cash.errors.continuity_invalid');
            }
            if ($countId !== null) {
                $last = DB::table('cash_continuity_counts')->where('site_id', $site->id)->orderByDesc('business_date')->orderByDesc('id')->first();
                if (! $last || (int) $last->id !== $countId || $last->difference_cents === null || (int) $last->difference_cents !== $signed
                    || DB::table('cash_continuity_adjustments')->where('count_id', $countId)->exists()) {
                    throw BusinessRuleException::make('cash.errors.continuity_invalid');
                }
                // A late entry must not make an old discrepancy silently correctable.
                $at = CarbonImmutable::parse($last->business_date, config('mouhim.timezone'));
                $original = $this->summary($site, $at);
                if (! $last->ledger_revision || $original['ledger_revision'] !== $last->ledger_revision || $original['expected'] !== (int) $last->expected_cents) {
                    throw BusinessRuleException::make('cash.errors.continuity_stale');
                }
            }
            DB::table('cash_continuity_adjustments')->insert(['id' => $id, 'site_id' => $site->id, 'business_date' => $date,
                'kind' => $kind, 'signed_cents' => $signed, 'reason' => $reason, 'count_id' => $countId, 'user_id' => $user->id, 'created_at' => now()]);
            $this->log($site, $user, 'cash_continuity_adjustment', ['id' => $id, 'kind' => $kind, 'signed_cents' => $signed, 'reason' => $reason, 'count_id' => $countId]);
        });
    }
}
