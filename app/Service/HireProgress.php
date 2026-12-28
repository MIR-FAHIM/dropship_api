<?php

namespace App\Service;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireSpend as Spend;
use Illuminate\Database\Eloquent\Builder;

/**
 * One answer to "what happens now, and who has to do it?" for a request that goes through the admin.
 * The dropshipper's, the expert's and the admin's page and the admin's "Needs you" list all use it.
 * The website has the words and tips for each key: src/components/freelance/hireSteps.jsx.
 */
class HireProgress
{
    public const DROPSHIPPER = 'dropshipper';
    public const EXPERT = 'expert';
    public const ADMIN = 'admin';

    /** key => [step, who has to act] as the admin sees it */
    private const KEYS = [
        'assign' => ['expert', self::ADMIN],
        'expert_declined' => ['expert', self::ADMIN],
        'price_refused' => ['expert', self::ADMIN],
        'price' => ['expert', self::DROPSHIPPER],         // another expert has another price
        'answer' => ['expert', self::EXPERT],
        'agree_total' => ['money', self::DROPSHIPPER],
        'start' => ['work', self::ADMIN],
        'work' => ['work', self::EXPERT],
        'check_spend' => ['work', self::ADMIN],
        'quiet' => ['work', self::ADMIN],                 // no update for some days
        'stop' => ['finish', self::ADMIN],                // the dropshipper wants to stop
        'budget_used' => ['finish', self::ADMIN],
        'finish' => ['finish', self::ADMIN],              // the expert says the work is done
        'pay' => ['finish', self::ADMIN],                 // ResellerBrain will give the marketer money
        'collect' => ['finish', self::ADMIN],             // the marketer will give money back
        'rate' => ['finish', self::DROPSHIPPER],
        'done' => ['finish', null],
        'declined' => [null, null],
        'cancelled' => [null, null],
    ];

    /** Only an accounts admin can do these; closing a job is one of them when money is locked. */
    private const ACCOUNTS = ['check_spend', 'stop', 'pay', 'collect'];
    private const CLOSES = ['budget_used', 'finish'];

    public function __construct(private readonly HireMoney $money)
    {
    }

    /**
     * {key, step, who, steps, amount?} for this viewer, or null for an older direct job.
     * A dropshipper is not told that an expert declined, and an expert is not told what the admin has to check.
     */
    public function for(Hire $hire, string $viewer, bool $accountsAdmin = true): ?array
    {
        if (!$hire->isViaAdmin()) {
            return null;
        }
        [$key, $amount] = in_array($hire->status, Hire::OPEN_STATUSES, true) ? [$this->open($hire), null] : $this->closed($hire, $viewer);
        [$step, $who] = self::KEYS[$key];

        if ($viewer === self::DROPSHIPPER) {
            [$key, $who] = match (true) {
                in_array($key, ['assign', 'expert_declined', 'price_refused'], true) => [$hire->status === Hire::STATUS_ACTIVE ? 'work' : 'assign', self::ADMIN],
                $key === 'budget_used' => ['finish', self::ADMIN],
                default => [$key, $who],
            };
            $step = $key === 'work' ? 'work' : $step;
        } elseif ($viewer === self::EXPERT) {
            $who = in_array($key, ['quiet', 'stop', 'budget_used', 'collect'], true) ? self::EXPERT : $who;
        } elseif ($this->hasSpendToCheck($hire) && !in_array($key, ['stop', 'start', 'assign', 'expert_declined', 'price_refused'], true)) {
            $key = 'check_spend'; // before the job can be closed, and while someone else is asked for something
            [$step, $who] = self::KEYS[$key];
        }
        $steps = HireMoney::billable($hire) ? ['request', 'expert', 'money', 'work', 'finish'] : ['request', 'expert', 'work', 'finish'];
        $next = ['key' => $key, 'step' => $step, 'who' => $who, 'steps' => $steps];
        if ($amount !== null) {
            $next['amount'] = $amount;
        }
        if ($viewer === self::ADMIN) { // false: tell this admin to ask an accounts admin
            $next['can'] = $accountsAdmin || !(in_array($key, self::ACCOUNTS, true) || ($hire->money_status && in_array($key, self::CLOSES, true)));
        }

        return $next;
    }

    /** Ids of the jobs in which this admin has something to do. $keys: only these. */
    public function waitingForAdmin(bool $accountsAdmin = true, ?array $keys = null): array
    {
        return Hire::with(['spends', 'payments'])->where('mode', Hire::MODE_ADMIN)
            // closed jobs only while money with the marketer may still be open
            ->where(fn ($q) => $q->whereIn('status', Hire::OPEN_STATUSES)->orWhere('money_status', Hire::MONEY_SETTLED)
                ->orWhereHas('payments', fn ($p) => $p->whereNull('voided_at')))
            ->get()->filter(function (Hire $hire) use ($accountsAdmin, $keys) {
                $next = $this->for($hire, self::ADMIN, $accountsAdmin);

                return $next['who'] === self::ADMIN && $next['can'] && (!$keys || in_array($next['key'], $keys, true));
            })->pluck('id')->all();
    }

    /** Jobs whose money waits for an accounts admin: ad spend to check, a stop request, or a marketer to pay after the job. */
    public function moneyWork(Builder $q): Builder
    {
        $ids = $this->waitingForAdmin(true, ['pay', 'collect']);

        return $q->where(fn ($w) => $w->where(fn ($m) => $m->moneyWork())->orWhereIn('id', $ids));
    }

    private function hasSpendToCheck(Hire $hire): bool
    {
        return $hire->money_status === Hire::MONEY_LOCKED && $this->money->spends($hire)->contains('status', Spend::PENDING);
    }

    private function open(Hire $hire): string
    {
        if ($hire->money_status === Hire::MONEY_LOCKED && $hire->stop_requested_at) {
            return 'stop';
        }
        $before = match ($hire->assign_status) {
            null => 'assign',
            Hire::ASSIGN_DECLINED => 'expert_declined',
            Hire::ASSIGN_PRICE_REFUSED => 'price_refused',
            Hire::ASSIGN_PRICE => 'price',
            Hire::ASSIGN_OFFERED => 'answer',
            default => null,
        };
        if ($before) {
            return $before;
        }
        if ($this->money->waitsForDropshipper($hire)) {
            return 'agree_total';
        }

        return match (true) {
            $hire->status !== Hire::STATUS_ACTIVE => 'start',
            $hire->work_done_at !== null => 'finish',
            $this->money->canSpend($hire) && $this->money->leftUsd($hire) < 1 => 'budget_used',
            $hire->is_quiet => 'quiet',
            default => 'work',
        };
    }

    /** @return array{0: string, 1: ?float} */
    private function closed(Hire $hire, string $viewer): array
    {
        if ($viewer === self::DROPSHIPPER) {
            return [$hire->status === Hire::STATUS_COMPLETED ? ($hire->rating ? 'done' : 'rate') : $hire->status, null];
        }
        $accounts = $this->money->accounts($hire);
        if ($viewer === self::EXPERT) {
            $accounts = $accounts->where('marketer_id', (int) $hire->freelancer_id);
        }
        if (($give = round($accounts->where('due', '>', 0)->sum('due'), 2)) > 0) {
            return ['pay', $give];
        }
        if (($back = round(-$accounts->where('due', '<', 0)->sum('due'), 2)) > 0) {
            return ['collect', $back];
        }

        return [$hire->status === Hire::STATUS_COMPLETED ? 'done' : $hire->status, null];
    }
}
