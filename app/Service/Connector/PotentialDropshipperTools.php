<?php

namespace App\Service\Connector;

use App\Models\FreelanceHire;
use App\Models\Order;
use App\Models\PotentialDropshipper;
use App\Models\Product;
use App\Models\ProductCampaignDropshipper;
use App\Models\User;
use App\Service\PotentialDropshipperService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin look-ups for the Potential Dropshippers page: who is on the list and why, and what happened with them.
 * The list itself comes from PotentialDropshipperService, so Claude and the page always show the same people.
 */
trait PotentialDropshipperTools
{
    private static array $steps = ['new' => 'to_invite', 'invited' => 'invited', 'agreed' => 'ready_to_start', 'running' => 'running'];

    private static array $paths = ['campaign' => 'campaign', 'marketing' => 'professional_marketing'];

    private static array $did = [
        'said_yes' => 'said_yes_or_needs_help', 'almost_ordered' => 'opened_quick_order_without_ordering',
        'never_ordered' => 'active_never_ordered', 'looking_again' => 'ordered_before_looking_again', 'active_seller' => 'ordered_in_last_14_days',
    ];

    private function potentialTools(array $page, array $pageRule, callable $dates, array $dateRules): array
    {
        $choice = fn (array $values, string $what = '') => array_filter(['type' => 'string', 'enum' => $values, 'description' => $what]);
        $levels = ['hot', 'warm', 'low'];
        $statuses = [...PotentialDropshipper::STATUSES, 'ordered'];

        return [
            'list_potential_dropshippers' => [
                'method' => 'listPotentialDropshippers',
                'title' => 'List potential dropshippers',
                'description' => 'The Potential Dropshippers page: dropshippers to bring to a campaign (advertise a product) or to professional marketing (hire an expert). For each one: points and why, products they open most, the step they are on, campaign products with answers, hire request, our note, follow-up date and orders. Highest points first, due follow-ups on top.',
                'properties' => [
                    'step' => $choice(array_values(self::$steps), 'to_invite: nothing sent yet. invited: waits for their answer. ready_to_start: said yes, needs help or asked for an expert. running: ad is on or an expert works for them.'),
                    'path' => $choice(array_values(self::$paths)),
                    'level' => $choice($levels, 'By points of the last 14 days. low: we work with them, but they are quiet now.'),
                    'what_they_did' => $choice(array_values(self::$did)),
                    'team_status' => $choice($statuses, 'What our team set; ordered is set when they order after we contacted them. Default: all but not_interested and hidden.'),
                    'follow_up_due' => ['type' => 'boolean', 'description' => 'Only those whose follow-up date is today or earlier.'],
                    'search' => ['type' => 'string', 'description' => 'Name.'],
                    'dropshipper_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this dropshipper.'],
                    'page' => $page,
                ],
                'rules' => [
                    'step' => ['nullable', 'in:' . implode(',', self::$steps)],
                    'path' => ['nullable', 'in:' . implode(',', self::$paths)],
                    'level' => ['nullable', 'in:' . implode(',', $levels)],
                    'what_they_did' => ['nullable', 'in:' . implode(',', self::$did)],
                    'team_status' => ['nullable', 'in:' . implode(',', $statuses)],
                    'follow_up_due' => ['nullable', 'boolean'],
                    'search' => ['nullable', 'string', 'max:100'],
                    'dropshipper_id' => ['nullable', 'integer', 'min:1'],
                ] + $pageRule,
            ],
            'potential_dropshippers_report' => [
                'method' => 'potentialDropshippersReport',
                'title' => 'Potential dropshippers: update report',
                'description' => 'Progress of the work with potential dropshippers. Now: how many are on each step, who is ready to start, who has a follow-up due. In the period: who was contacted or invited, what they answered, who asked for an expert, and who ordered after we contacted or invited them, latest first.',
                'properties' => ['page' => $page] + $dates('Default 6 days before the last day, so 7 days in all.'),
                'rules' => $dateRules + $pageRule,
            ],
        ];
    }

    private function listPotentialDropshippers(array $input): array
    {
        $list = app(PotentialDropshipperService::class)->list();
        $step = array_search($input['step'] ?? null, self::$steps, true);
        $path = array_search($input['path'] ?? null, self::$paths, true);
        $did = array_search($input['what_they_did'] ?? null, self::$did, true);
        $one = $input['dropshipper_id'] ?? null;
        $open = $this->openPeople($list['people']);

        $found = $list['people']
            ->filter(fn ($p) => isset($input['team_status']) ? $p['status'] === $input['team_status'] : ($one || !$this->putAway($p)))
            ->when($one, fn ($c) => $c->where('id', $one))
            ->when($step, fn ($c) => $c->where('stage', $step))
            ->when($path, fn ($c) => $c->where('track', $path))
            ->when($did, fn ($c) => $c->where('group', $did))
            ->when(isset($input['level']), fn ($c) => $c->where('level', $input['level']))
            ->when(!empty($input['follow_up_due']), fn ($c) => $c->where('due', true))
            ->when(isset($input['search']), fn ($c) => $c->filter(fn ($p) => mb_stripos((string) $p['name'], trim($input['search'])) !== false))
            ->values();
        $no = (int) ($input['page'] ?? 1);

        return [
            'points_counted' => ['from' => $list['from'], 'to' => $list['to'], 'hot_from' => $list['rules']['hot'], 'warm_from' => $list['rules']['warm']],
            'whole_list' => $this->potentialCounts($open),
            'total_found' => $found->count(), 'page' => $no, 'pages' => max(1, (int) ceil($found->count() / self::PAGE_SIZE)),
            'people' => $found->forPage($no, self::PAGE_SIZE)->map(fn ($p) => $this->potentialPerson($p))->values()->all(),
            'link' => $this->website('admin-panel/dropshippers/potential'),
        ];
    }

    private function potentialDropshippersReport(array $input): array
    {
        $to = $this->day($input['to'] ?? null)->endOfDay();
        $from = isset($input['from']) ? $this->day($input['from']) : $to->copy()->startOfDay()->subDays(6);
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $open = $this->openPeople(app(PotentialDropshipperService::class)->list()['people']);
        $short = fn (Collection $people) => $people->take(self::LIST_LIMIT)->map(fn ($p) => [
            'id' => $p['id'], 'name' => PrivateText::clean($p['name']), 'points' => $p['score'], 'path' => self::$paths[$p['track']] ?? null,
            'answers' => array_values(array_filter(array_map(fn ($r) => self::RECOMMENDATION_ANSWERS[$r['answer']] ?? null, $p['recommended']))),
            'hire_request' => $p['hire']['status'] ?? null, 'follow_up_on' => $p['follow_up_on'], 'our_note' => PrivateText::clean($p['note']),
        ])->values()->all();

        $events = $this->potentialEvents(...$this->utc($from, $to));
        $page = (int) ($input['page'] ?? 1);

        return [
            'now' => $this->potentialCounts($open) + [
                'follow_up_due_people' => $short($open->where('due', true)),
                'ready_to_start_people' => $short($open->where('stage', 'agreed')),
                'running_people' => $short($open->where('stage', 'running')),
            ],
            'period' => $this->periodText($from, $to),
            'in_period' => $events->groupBy('what')->map(fn ($e) => ['times' => $e->count(), 'people' => $e->pluck('dropshipper.id')->unique()->count()])->all(),
            'meaning' => 'The period covers every dropshipper, also those who are not on the list now, but not accounts marked as hidden. Only the last contact, the last marketing invitation and the last answer of each person or product are kept, so older ones can be missing. An order after contact does not prove that the contact caused it. Cancelled orders are left out.',
            'total_found' => $events->count(), 'page' => $page, 'pages' => max(1, (int) ceil($events->count() / self::LIST_LIMIT)),
            'updates' => $events->forPage($page, self::LIST_LIMIT)->map(fn ($e) => ['at' => $this->time($e['at'])] + array_filter($e, fn ($v) => $v !== null))->values()->all(),
            'link' => $this->website('admin-panel/dropshippers/potential'),
        ];
    }

    /** Everything that happened between two UTC times, latest first. */
    private function potentialEvents(Carbon $from, Carbon $to): Collection
    {
        $between = [$from, $to];
        $in = fn ($at) => $at && $at->betweenIncluded($from, $to);
        $work = PotentialDropshipper::with('editor:id,name')->get();
        $hidden = $work->where('status', 'hidden')->pluck('user_id');
        $campaigns = ProductCampaignDropshipper::with('addedBy:id,name')->whereNotIn('user_id', $hidden)->get();
        $hires = FreelanceHire::whereNotIn('dropshipper_id', $hidden)
            ->where(fn ($q) => $q->whereBetween('created_at', $between)->orWhereBetween('accepted_at', $between)->orWhereBetween('completed_at', $between)->orWhereBetween('cancelled_at', $between))->get();

        $events = collect();
        $add = function (string $what, $at, int $userId, array $more = []) use ($events, $in) {
            $in($at) && $events->push(['what' => $what, 'at' => $at, 'dropshipper' => ['id' => $userId]] + $more);
        };
        foreach ($work->where('status', '!=', 'hidden') as $w) {
            $by = ['last_changed_by' => PrivateText::clean($w->editor?->name)];
            $add('added_to_the_list_by_hand', $w->added_at, $w->user_id, $by);
            $add('invited_to_professional_marketing', $w->marketing_invited_at, $w->user_id, $by);
            // An invitation also marks them as contacted: that is one event, not two.
            if (!$w->marketing_invited_at || !$w->contacted_at || abs($w->contacted_at->diffInSeconds($w->marketing_invited_at)) > 5) {
                $add('contacted', $w->contacted_at, $w->user_id, $by + ['our_note' => PrivateText::clean($w->note)]);
            }
            if ($w->status === 'not_interested') {
                $add('marked_not_interested', $w->status_at, $w->user_id, $by + ['our_note' => PrivateText::clean($w->note)]);
            }
        }
        foreach ($campaigns as $c) {
            $product = ['product_id' => (int) $c->product_id];
            $add('invited_to_campaign', $c->created_at, $c->user_id, $product + ['by' => PrivateText::clean($c->addedBy?->name)]);
            $add('answered_campaign', $c->answered_at, $c->user_id, $product + ['answer' => self::RECOMMENDATION_ANSWERS[$c->answer] ?? null]);
        }
        foreach ($hires as $h) {
            $job = ['job' => PrivateText::clean($h->title)];
            $add('asked_for_an_expert', $h->created_at, $h->dropshipper_id, $job);
            $add('expert_started', $h->accepted_at, $h->dropshipper_id, $job);
            $add('expert_job_completed', $h->completed_at, $h->dropshipper_id, $job);
            $add('expert_request_cancelled', $h->cancelled_at, $h->dropshipper_id, $job);
        }

        // Orders placed after the first time we reached out to them.
        $first = collect();
        foreach ([...$campaigns->map(fn ($c) => [$c->user_id, $c->created_at]), ...$work->where('status', '!=', 'hidden')->flatMap(fn ($w) => [[$w->user_id, $w->contacted_at], [$w->user_id, $w->marketing_invited_at]])] as [$id, $at]) {
            if ($at && (!$first->has($id) || $at->lt($first[$id]))) {
                $first[$id] = $at;
            }
        }
        $orders = Order::whereIn('user_id', $first->keys())->whereBetween('created_at', $between)->where('status', '!=', Order::STATUS_CANCELLED)
            ->get(['id', 'user_id', 'order_number', 'total', 'created_at']);
        foreach ($orders as $o) {
            if ($o->created_at->gte($first[$o->user_id])) {
                $add('ordered_after_contact', $o->created_at, $o->user_id, ['order_number' => $o->order_number, 'total' => (float) $o->total]);
            }
        }

        $dropshippers = User::where('user_type', 'dropshipper')->whereIn('id', $events->pluck('dropshipper.id')->unique())->pluck('name', 'id');
        $products = Product::whereIn('id', $events->pluck('product_id')->filter()->unique())->pluck('name', 'id');

        return $events->filter(fn ($e) => $dropshippers->has($e['dropshipper']['id']))->sortByDesc('at')->values()->map(function ($e) use ($dropshippers, $products) {
            $e['dropshipper']['name'] = PrivateText::clean($dropshippers[$e['dropshipper']['id']]);
            if (isset($e['product_id'])) {
                $e['product'] = $products[$e['product_id']] ?? 'Deleted product';
            }

            return $e;
        });
    }

    private function putAway(array $p): bool
    {
        return in_array($p['status'], ['not_interested', 'hidden'], true);
    }

    private function openPeople(Collection $people): Collection
    {
        return $people->reject(fn ($p) => $this->putAway($p))->values();
    }

    private function potentialCounts(Collection $open): array
    {
        $count = fn (string $key, array $names) => collect($names)->mapWithKeys(fn ($name, $value) => [$name => $open->where($key, $value)->count()])->all();

        return [
            'people' => $open->count(),
            'steps' => $count('stage', self::$steps),
            'levels' => $count('level', ['hot' => 'hot', 'warm' => 'warm', 'low' => 'low']),
            'paths' => $count('track', self::$paths),
            'what_they_did' => $count('group', self::$did),
            'follow_up_due' => $open->where('due', true)->count(),
        ];
    }

    private function potentialPerson(array $p): array
    {
        return [
            'id' => $p['id'],
            'name' => PrivateText::clean($p['name']),
            'joined_at' => $this->time($p['joined_at']),
            'points' => $p['score'],
            'level' => $p['level'],
            'why' => array_map(fn ($r) => [
                'did' => $r['key'], 'value' => $r['key'] === 'answered' ? (self::RECOMMENDATION_ANSWERS[$r['value']] ?? $r['value']) : $r['value'], 'points' => $r['points'],
            ], $p['reasons']),
            'what_they_did' => self::$did[$p['group']],
            'step' => self::$steps[$p['stage']],
            'path' => self::$paths[$p['track']] ?? null,
            'last_opened_a_product_at' => $this->time($p['last_open_at']),
            'opens_most' => array_map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'times' => $x['opens'], 'can_be_ordered_now' => (bool) $x['is_orderable']], $p['products']),
            'campaign_products' => array_map(fn ($r) => [
                'id' => $r['product_id'], 'name' => $r['name'], 'invited_at' => $this->time($r['invited_at']), 'seen_at' => $this->time($r['seen_at']),
                'answer' => self::RECOMMENDATION_ANSWERS[$r['answer']] ?? 'no_answer', 'answered_at' => $this->time($r['answered_at']), 'status_set_in_admin' => $r['status'],
            ], $p['recommended']),
            'professional_marketing' => [
                'last_invited_at' => $this->time($p['marketing_invited_at']),
                'hire_request' => $p['hire'] ? ['title' => PrivateText::clean($p['hire']['title']), 'status' => $p['hire']['status'], 'requested_at' => $this->time($p['hire']['requested_at'])] : null,
            ],
            'orders' => ['all' => $p['orders'], 'completed' => $p['orders_completed'], 'last_at' => $this->time($p['last_order_at'])],
            'our_work' => [
                'status' => $p['status'], 'contacted_at' => $this->time($p['contacted_at']), 'follow_up_on' => $p['follow_up_on'], 'follow_up_due' => $p['due'],
                'note' => PrivateText::clean($p['note']), 'last_changed_by' => PrivateText::clean($p['updated_by']), 'added_by_hand' => $p['added'],
            ],
            'link' => $this->website("admin-panel/dropshippers/{$p['id']}"),
        ];
    }
}
