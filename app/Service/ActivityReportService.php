<?php

namespace App\Service;

use App\Models\ActivityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin activity report: what users did today / this week / this month.
 *
 * This is the one place for every activity. Most are counted from the table that already
 * stores them (orders, logins, leads ...); website visits, cart adds, daily app use, panel pages
 * and "contact us" clicks come from activity_logs; buttons in the dropshipper panel ('codes')
 * come from activity_events. Points per activity are in ActivityPoints.
 * Every source query returns three columns:
 *   uid    - the user who did it (NULL = guest / unknown account)
 *   detail - optional text shown in the "who" list (failed login identifier, error message)
 *   at     - when it happened (UTC, like every timestamp in this database)
 */
class ActivityReportService
{
    public const TZ = 'Asia/Dhaka';
    public const PERIODS = ['day', 'week', 'month'];
    /** Our own team. They are shown in the report but never bring points to a day. */
    public const STAFF_ROLES = ['admin', 'superadmin', 'product manager'];
    public const MAX_POINT_DAYS = 92;
    public const USER_TYPES = ['dropshipper', 'marketer', 'vendor', 'admin', 'guest', 'other'];

    /** Panel buttons that have a line of their own below, counted from their own table. */
    private const CODES_COUNTED_ELSEWHERE = [
        'facebook.post_publish', 'payment_account.add', 'fbpage.connect_start', 'fbpage.reconnect', 'claude.connected',
        'experts.hire_request', 'hires.message_send', 'sourcing.submit', 'campaign.answer', 'takecare.submit', 'partnership.accept',
    ];

    /** These lines carry the account that gained something, not a person who was busy at that moment. */
    private const NOT_DONE_BY_USER = ['went_quiet', 'landing_page_orders', 'team_joins'];

    private array $tableExists = [];

    public function __construct(private ActivityPoints $points)
    {
    }

    /**
     * Report lines in display order. measure: 'users' = count distinct people,
     * 'events' = count every row (each line also returns the other number).
     */
    public function definitions(): array
    {
        return [
            // Sign-in & accounts
            'site_visits' => ['section' => 'access', 'measure' => 'events', 'tables' => ['activity_logs']],
            'active_users' => ['section' => 'access', 'measure' => 'users', 'tables' => ['api_tokens', 'activity_logs']],
            'logins' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_success_logs']],
            'login_wrong_password' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_errors']],
            'login_unknown_account' => ['section' => 'access', 'measure' => 'events', 'tables' => ['login_errors']],
            'login_blocked' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_errors']],
            'password_changed' => ['section' => 'access', 'measure' => 'users', 'tables' => ['password_change_logs']],
            'password_reset' => ['section' => 'access', 'measure' => 'users', 'tables' => ['password_change_logs']],
            'registrations' => ['section' => 'access', 'measure' => 'users', 'tables' => ['users']],
            'registration_failed' => ['section' => 'access', 'measure' => 'events', 'tables' => ['registration_error_logs']],

            // Shopping & orders
            'product_clicks' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['product_clicks']],
            'product_searches' => ['section' => 'orders', 'measure' => 'events', 'codes' => ['catalog.search', 'catalog.category_select']],
            'favourites' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['marketer_starred_products'], 'codes' => ['product.favourite_add']],
            'product_downloads' => ['section' => 'orders', 'measure' => 'events', 'codes' => ['product.download_assets', 'product.copy_title',
                'product.copy_description', 'product.video_download', 'product.video_copy_link', 'social.copy_caption', 'qa.copy_answer']],
            'cart_adds' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['cart_items', 'carts', 'activity_logs']],
            'checkout_tries' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['checkout_attempts']],
            'orders_placed' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['orders']],
            'order_failed' => ['section' => 'orders', 'measure' => 'users', 'tables' => ['order_error_logs']],
            'landing_pages_created' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['reseller_product_pages']],
            'landing_page_orders' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['landing_page_orders']],
            'reviews_written' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['reviews']],

            // Selling tools
            'claude_connected' => ['section' => 'tools', 'measure' => 'users', 'tables' => ['connector_grants']],
            'claude_used' => ['section' => 'tools', 'measure' => 'users', 'codes' => ['claude.used']],
            'facebook_pages_connected' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['facebook_pages']],
            'facebook_posts' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['facebook_posts']],
            'websites_connected' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['partner_stores']],
            'take_care_forms' => ['section' => 'tools', 'measure' => 'users', 'tables' => ['nursing_cases']],
            'campaign_answers' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['product_campaign_dropshippers']],
            'videos_watched' => ['section' => 'tools', 'measure' => 'events', 'codes' => ['product.video_play', 'learning.video_play']],
            'referral_shares' => ['section' => 'tools', 'measure' => 'events', 'codes' => ['team.copy_link', 'team.share']],
            'team_joins' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['users']],
            'feed_activity' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['feed_post_comments', 'feed_post_reactions']],
            'panel_pages' => ['section' => 'tools', 'measure' => 'events', 'tables' => ['activity_logs'], 'codes' => [ActivityEventCatalog::PAGE_VIEW]],
            'panel_actions' => ['section' => 'tools', 'measure' => 'events', 'codes' => null], // every other button: see codesFor()

            // Marketers, experts, suppliers
            'hire_requests' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['freelance_hires']],
            'hire_messages' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['freelance_hire_updates']],
            'sourcing_requests' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['partner_product_requirements']],
            'marketer_partnerships' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['marketer_clients']],
            'marketer_invites' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['marketer_invitations']],
            'marketer_services' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['marketer_services', 'marketer_proofs']],
            'products_added' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['products']],
            'supplier_order_updates' => ['section' => 'partners', 'measure' => 'events', 'tables' => ['order_status_histories', 'orders']],

            // Leads & contact
            'dropshipper_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['leads']],
            'went_quiet' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['leads']],
            'supplier_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['leads']],
            'ecommerce_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['ecommerce_website_leads']],
            'contact_clicks' => ['section' => 'leads', 'measure' => 'users', 'tables' => ['activity_logs']],
            'whatsapp_chats' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['wa_messages', 'wa_conversations']],
            'support_tickets' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['support_tickets']],

            // Money & KYC
            'kyc_uploads' => ['section' => 'money', 'measure' => 'users', 'tables' => ['documents_kyc']],
            'payment_accounts' => ['section' => 'money', 'measure' => 'users', 'tables' => ['user_bank_accounts']],
            'wallet_topups' => ['section' => 'money', 'measure' => 'events', 'tables' => ['wallet_topups']],
            'withdraw_requests' => ['section' => 'money', 'measure' => 'events', 'tables' => ['withdraw_requests']],
        ];
    }

    /**
     * @return array{period:string, from:Carbon, to:Carbon, period_end:Carbon} Dhaka-time bounds;
     *         `to` is capped at now so "this week" stops at the current moment.
     */
    public function range(string $period, ?string $date = null): array
    {
        $anchor = $date ? Carbon::parse($date, self::TZ) : now(self::TZ);

        [$from, $end] = match ($period) {
            'week' => [$anchor->copy()->startOfWeek(Carbon::SATURDAY), $anchor->copy()->endOfWeek(Carbon::FRIDAY)],
            'month' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
            default => [$anchor->copy()->startOfDay(), $anchor->copy()->endOfDay()],
        };

        $now = now(self::TZ);

        return [
            'period' => $period,
            'from' => $from,
            'to' => $end->gt($now) ? $now : $end,
            'period_end' => $end,
        ];
    }

    /** With $hour (0-23, only for a day) the lines hold just that hour of the day. */
    public function report(string $period, ?string $date = null, ?int $hour = null): array
    {
        $range = $this->range($period, $date);
        $hour = $period === 'day' ? $hour : null;
        $lines = [];
        $each = $this->points->refresh()->all();

        foreach ($this->definitions() as $key => $def) {
            $line = ['key' => $key, 'section' => $def['section'], 'measure' => $def['measure'], 'events' => 0, 'users' => 0, 'by_type' => []];

            $base = $this->rows($key, $range['from'], $range['to'], $hour);
            if ($base) {
                $typeExpr = $this->typeExpression();
                // The type is worked out in the inner query: strict MySQL refuses to group by the long expression itself.
                $typed = DB::query()->fromSub($base, 'a')->leftJoin('users as u', 'u.id', '=', 'a.uid')->selectRaw("{$typeExpr} as utype, a.uid, a.n");
                $rows = DB::query()->fromSub($typed, 'x')
                    ->selectRaw('x.utype, SUM(x.n) as events, COUNT(DISTINCT x.uid) as users')
                    ->groupBy('x.utype')
                    ->get();

                foreach ($rows as $row) {
                    $type = $row->utype;
                    $line['by_type'][$type]['events'] = ($line['by_type'][$type]['events'] ?? 0) + (int) $row->events;
                    $line['by_type'][$type]['users'] = ($line['by_type'][$type]['users'] ?? 0) + (int) $row->users;
                    $line['events'] += (int) $row->events;
                    $line['users'] += (int) $row->users;
                }

                // "users" for the guest bucket is 0 (no account); keep events as the count there.
            }

            $points = $each[$key] ?? 0;
            $counted = match (true) {
                !$line['events'] || !$points => 0,
                $hour !== null => $this->countedPerHour($key, $range['from'], $range['to'])[$hour]['counted'] ?? 0,
                default => array_sum(array_column($this->countedPerDay($key, $range['from'], $range['to']), 'counted')),
            };
            $lines[] = $line + ['points_each' => $points, 'daily_limit' => $this->points->dailyLimit($key), 'points' => $counted * $points];
        }

        return [
            'period' => $range['period'],
            'hour' => $hour,
            'timezone' => self::TZ,
            'from' => $range['from']->toIso8601String(),
            'to' => $range['to']->toIso8601String(),
            'period_end' => $range['period_end']->toIso8601String(),
            'points' => array_sum(array_column($lines, 'points')),
            'lines' => $lines,
        ];
    }

    /**
     * Total points of every Dhaka day in the range (both days included), oldest first, with the
     * points of each activity. Today is counted until now.
     */
    public function pointsPerDay(string $from, string $to): array
    {
        $today = now(self::TZ)->toDateString();
        $to = min($to, $today);
        $start = Carbon::parse(min($from, $to), self::TZ)->startOfDay();
        $end = Carbon::parse($to, self::TZ)->endOfDay();
        if ($start->lt($end->copy()->subDays(self::MAX_POINT_DAYS - 1)->startOfDay())) {
            $start = $end->copy()->subDays(self::MAX_POINT_DAYS - 1)->startOfDay();
        }

        $days = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $days[$d->toDateString()] = ['day' => $d->toDateString(), 'points' => 0, 'people' => 0, 'orders' => 0, 'registrations' => 0, 'activities' => []];
        }
        foreach ($this->points->refresh()->all() as $key => $points) {
            $used = ['active_users' => 'people', 'orders_placed' => 'orders', 'registrations' => 'registrations'][$key] ?? null;
            if (!$points && !$used) {
                continue;
            }
            foreach ($this->countedPerDay($key, $start, $end) as $day => $row) {
                if (!isset($days[$day])) {
                    continue;
                }
                if ($used) {
                    $days[$day][$used] = $used === 'people' ? $row['people'] : $row['counted'];
                }
                if ($row['counted'] * $points) {
                    $days[$day]['points'] += $row['counted'] * $points;
                    $days[$day]['activities'][$key] = $row['counted'] * $points;
                }
            }
        }

        $since = $this->hasTable('activity_logs')
            ? DB::table('activity_logs')->where('action', ActivityLog::SITE_VISIT)->min('created_at') : null;

        return [
            'timezone' => self::TZ,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'today' => $today,
            'visits_since' => $since ? Carbon::parse($since, 'UTC')->setTimezone(self::TZ)->toDateString() : null,
            'days' => array_map(fn ($d) => ['activities' => (object) $d['activities']] + $d, array_values($days)),
        ];
    }

    /**
     * One Dhaka day split into its 24 hours. Points and events add up to the day's totals: a daily
     * limit is used up from the first hour on. People and points are without our own team.
     */
    public function hoursOfDay(?string $date = null): array
    {
        ['from' => $from, 'to' => $to] = $this->range('day', $date);
        $hours = array_map(fn ($h) => ['hour' => $h, 'points' => 0, 'people' => [], 'orders' => 0, 'registrations' => 0, 'events' => [], 'activities' => []], range(0, 23));

        $each = $this->points->refresh()->all();
        foreach (array_keys($this->definitions()) as $key) {
            foreach ($this->countedPerHour($key, $from, $to) as $h => $row) {
                $hours[$h]['events'][$key] = $row['events'];
                if ($points = $row['counted'] * ($each[$key] ?? 0)) {
                    $hours[$h]['points'] += $points;
                    $hours[$h]['activities'][$key] = $points;
                }
                if (!in_array($key, self::NOT_DONE_BY_USER, true)) {
                    $hours[$h]['people'] += $row['people'];
                }
            }
        }

        $now = now(self::TZ);

        return [
            'timezone' => self::TZ,
            'day' => $from->toDateString(),
            // The hour that is running now, when the day is today; later hours have not happened yet.
            'current_hour' => $from->isSameDay($now) ? $now->hour : null,
            // Panel buttons of old days are only kept as one number per day, so they have no hour.
            'panel_without_hour' => $this->panelIsSummary($from),
            'hours' => array_map(fn ($h) => [
                'people' => count($h['people']),
                'orders' => $h['events']['orders_placed'] ?? 0,
                'registrations' => $h['events']['registrations'] ?? 0,
                'events' => (object) $h['events'],
                'activities' => (object) $h['activities'],
            ] + $h, $hours),
        ];
    }

    /** The points table of the report page: every activity with its points and daily limit. */
    public function pointsTable(): array
    {
        $points = $this->points->refresh()->all();

        return collect($this->definitions())->map(fn ($def, $key) => [
            'key' => $key, 'section' => $def['section'], 'points' => $points[$key] ?? 0,
            'default' => ActivityPoints::DEFAULTS[$key][0] ?? 0, 'daily_limit' => $this->points->dailyLimit($key),
            'editable' => isset(ActivityPoints::DEFAULTS[$key]),
        ])->values()->all();
    }

    /**
     * One activity per Dhaka day without our own team, each person only up to the daily limit.
     *
     * @return array<string, array{counted:int, people:int}>
     */
    private function countedPerDay(string $key, Carbon $from, Carbon $to): array
    {
        $rows = $this->rows($key, $from, $to);
        if (!$rows) {
            return [];
        }
        // Bangladesh is always UTC+6.
        $day = $this->isSqlite() ? "date(b.at, '+6 hours')" : 'DATE(DATE_ADD(b.at, INTERVAL 6 HOUR))';
        $limit = $this->points->dailyLimit($key);
        $guestLimit = ActivityPoints::GUEST_LIMITS[$key] ?? null;
        $cap = fn (?int $max) => $max === null ? 'x.n' : "CASE WHEN x.n > {$max} THEN {$max} ELSE x.n END";

        return DB::query()
            ->fromSub(DB::query()->fromSub($rows, 'b')->selectRaw("{$day} as d, b.uid, SUM(b.n) as n")->groupByRaw('d, b.uid'), 'x')
            ->leftJoin('users as u', 'u.id', '=', 'x.uid')
            ->whereRaw('NOT '.$this->staffSql())
            ->selectRaw("x.d as d, SUM(CASE WHEN x.uid IS NULL THEN {$cap($guestLimit)} ELSE {$cap($limit)} END) as counted, COUNT(DISTINCT x.uid) as people")
            ->groupBy('x.d')->get()
            ->mapWithKeys(fn ($r) => [(string) $r->d => ['counted' => (int) $r->counted, 'people' => (int) $r->people]])->all();
    }

    /**
     * One activity per hour of one Dhaka day. events = everyone; counted (for points) and people =
     * without our own team, with the daily limit used up in the order of the day.
     *
     * @return array<int, array{events:int, counted:int, people:array<int, true>}>
     */
    private function countedPerHour(string $key, Carbon $from, Carbon $to): array
    {
        $rows = $this->rows($key, $from, $to, timedOnly: true);
        if (!$rows) {
            return [];
        }
        $hour = $this->isSqlite() ? "CAST(strftime('%H', b.at, '+6 hours') AS INTEGER)" : 'HOUR(DATE_ADD(b.at, INTERVAL 6 HOUR))';
        $found = DB::query()
            ->fromSub(DB::query()->fromSub($rows, 'b')->selectRaw("{$hour} as h, b.uid, SUM(b.n) as n")->groupByRaw('h, b.uid'), 'x')
            ->leftJoin('users as u', 'u.id', '=', 'x.uid')
            ->selectRaw('x.h, x.uid, x.n, CASE WHEN '.$this->staffSql().' THEN 1 ELSE 0 END as staff')
            ->orderBy('x.h')->get();

        $limit = $this->points->dailyLimit($key);
        $guestLimit = ActivityPoints::GUEST_LIMITS[$key] ?? null;
        $used = $hours = [];
        foreach ($found as $row) {
            $h = (int) $row->h;
            $hours[$h] ??= ['events' => 0, 'counted' => 0, 'people' => []];
            $hours[$h]['events'] += (int) $row->n;
            if ($row->staff) {
                continue;
            }
            $who = $row->uid ?? 'guest';
            $max = $row->uid === null ? $guestLimit : $limit;
            $before = $used[$who] ?? 0;
            $used[$who] = $max === null ? $before + (int) $row->n : min($max, $before + (int) $row->n);
            $hours[$h]['counted'] += $used[$who] - $before;
            if ($row->uid !== null) {
                $hours[$h]['people'][(int) $row->uid] = true;
            }
        }

        return $hours;
    }

    /**
     * Who did one activity in the period: one row per user (or per failed
     * identifier for unknown accounts), busiest first.
     */
    public function people(string $key, string $period, ?string $date = null, ?string $userType = null, int $limit = 200, ?int $hour = null): array
    {
        $range = $this->range($period, $date);
        $base = $this->rows($key, $range['from'], $range['to'], $period === 'day' ? $hour : null);
        if (!$base) {
            return ['key' => $key, 'rows' => [], 'truncated' => false];
        }

        // Group known users by id; rows without a user by their detail (e.g. the phone tried).
        $grouped = DB::query()->fromSub(
            DB::query()->fromSub($base, 'b')->selectRaw('b.uid, b.detail, b.at, b.n, CASE WHEN b.uid IS NULL THEN b.detail ELSE NULL END as gkey'),
            'a'
        )
            ->leftJoin('users as u', 'u.id', '=', 'a.uid')
            ->selectRaw('a.uid, a.gkey, SUM(a.n) as times, MAX(a.at) as last_at, MAX(a.detail) as detail, MAX(u.name) as name, MAX(u.phone) as phone, MAX(u.email) as email, MAX('.$this->typeExpression().') as user_type')
            ->groupBy('a.uid', 'a.gkey')
            ->orderByDesc('times')
            ->orderByDesc('last_at');

        if ($userType) {
            $grouped->whereRaw($this->typeExpression().' = ?', [$userType]);
        }

        $rows = $grouped->limit($limit + 1)->get();
        $truncated = $rows->count() > $limit;

        return [
            'key' => $key,
            'from' => $range['from']->toIso8601String(),
            'to' => $range['to']->toIso8601String(),
            'truncated' => $truncated,
            'rows' => $rows->take($limit)->map(fn ($r) => [
                'user_id' => $r->uid !== null ? (int) $r->uid : null,
                'name' => $r->name,
                'phone' => $r->phone,
                'email' => $r->email,
                'user_type' => $r->user_type,
                'times' => (int) $r->times,
                'last_at' => $r->last_at ? Carbon::parse($r->last_at, 'UTC')->setTimezone(self::TZ)->toIso8601String() : null,
                'detail' => $this->formatDetail($key, $r->detail),
            ])->values()->all(),
        ];
    }

    /** Everything of one activity as uid, detail, at, n (n = how many times this row stands for), or null when nothing can be read.
     *  $hour keeps one hour of the day $from; $timedOnly leaves out what has no hour. */
    private function rows(string $key, Carbon $from, Carbon $to, ?int $hour = null, bool $timedOnly = false): ?Builder
    {
        if ($hour !== null) {
            $start = $from->copy()->startOfDay()->addHours($hour)->utc();
            $day = $this->rows($key, $from, $to, timedOnly: true);

            // Taken from the whole day, so "once per day" lines stay in the hour they first happened.
            return $day ? DB::query()->fromSub($day, 'd')->selectRaw('d.uid, d.detail, d.at, d.n')
                ->where('d.at', '>=', $start->toDateTimeString())->where('d.at', '<', $start->copy()->addHour()->toDateTimeString()) : null;
        }

        $table = $this->source($key, $from, $to);
        $table = $table ? DB::query()->fromSub($table, 't')->selectRaw('t.uid, t.detail, t.at, 1 as n') : null;
        $panel = $timedOnly && $this->panelIsSummary($from) ? null : $this->panelRows($key, $from, $to);

        return $table && $panel ? $table->unionAll($panel) : ($table ?? $panel);
    }

    /** The panel buttons of one line. null in definitions() = every button no other line counts. */
    private function codesFor(string $key): array
    {
        $def = $this->definitions()[$key] ?? [];
        if (!array_key_exists('codes', $def)) {
            return [];
        }
        if ($def['codes'] !== null) {
            return $def['codes'];
        }
        $used = array_merge(self::CODES_COUNTED_ELSEWHERE, ...array_values(array_filter(array_column($this->definitions(), 'codes'))));

        return array_values(array_diff(array_keys(ActivityEventCatalog::TYPES), $used));
    }

    /** Single panel events are deleted after a while; then only the number per day is left. */
    private function panelIsSummary(Carbon $from): bool
    {
        return !$from->gt(now()->subDays(ActivityEventService::RAW_DAYS));
    }

    /** Panel buttons: single rows while they are kept, daily summaries for older days. */
    private function panelRows(string $key, Carbon $from, Carbon $to): ?Builder
    {
        $codes = $this->codesFor($key);
        if (!$codes || !$this->hasTable('activity_events')) {
            return null;
        }
        if (!$this->panelIsSummary($from)) {
            return DB::table('activity_events as e')->join('activity_event_types as t', 't.id', '=', 'e.event_type_id')
                ->whereIn('t.code', $codes)
                ->whereBetween('e.created_at', [$from->copy()->utc(), $to->copy()->utc()])
                ->selectRaw('e.user_id as uid, '.($key === 'panel_actions' ? 't.label_bn' : 'e.value').' as detail, e.created_at as at, 1 as n');
        }
        $midnight = $this->isSqlite() ? "s.day || ' 00:00:00'" : "CONCAT(s.day, ' 00:00:00')";

        return DB::table('activity_daily_users as s')->join('activity_event_types as t', 't.id', '=', 's.event_type_id')
            ->whereIn('t.code', $codes)
            ->whereBetween('s.day', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("s.user_id as uid, NULL as detail, {$midnight} as at, s.count as n");
    }

    private function hasTable(string $table): bool
    {
        return $this->tableExists[$table] ??= Schema::hasTable($table);
    }

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** Source query for one activity from its own table, or null when it has none. */
    public function source(string $key, Carbon $from, Carbon $to): ?Builder
    {
        $def = $this->definitions()[$key] ?? null;
        if (!$def || empty($def['tables'])) {
            return null;
        }
        foreach ($def['tables'] as $table) {
            if (!$this->hasTable($table)) {
                return null;
            }
        }

        // DB timestamps are UTC (app timezone): compare in UTC.
        $between = [$from->copy()->setTimezone('UTC'), $to->copy()->setTimezone('UTC')];
        $simple = fn (string $table, string $userCol, string $atCol = 'created_at') => DB::table($table)
            ->selectRaw("{$userCol} as uid, NULL as detail, {$atCol} as at")
            ->whereBetween($atCol, $between);

        // Rows of activity_logs; the subject says what exactly (page, product, channel).
        $logged = fn (string $action) => DB::table('activity_logs')->selectRaw('user_id as uid, subject as detail, created_at as at')
            ->where('action', $action)->whereBetween('created_at', $between);

        $loginMessages = [
            'login_wrong_password' => ['Incorrect password'],
            'login_unknown_account' => ['No account found for this email address', 'No account found for this phone number'],
            'login_blocked' => ['Account inactive or banned', 'Partner application pending', 'Partner application rejected'],
        ];

        return match ($key) {
            'site_visits' => $logged(ActivityLog::SITE_VISIT),
            'panel_pages' => $logged(ActivityLog::PANEL_PAGE),
            'registration_failed' => DB::table('registration_error_logs')->selectRaw('user_id as uid, message as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'favourites' => $simple('marketer_starred_products', 'marketer_user_id'),
            'checkout_tries' => DB::table('checkout_attempts')->selectRaw('user_id as uid, product_name as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'reviews_written' => $simple('reviews', 'user_id'),

            'claude_connected' => $simple('connector_grants', 'user_id', 'code_used_at')->where('audience', 'dropshipper'),
            'facebook_pages_connected' => DB::table('facebook_pages')->selectRaw('user_id as uid, page_name as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'facebook_posts' => $simple('facebook_posts', 'user_id')->whereNotNull('user_id')->where('status', '!=', 'failed'),
            'websites_connected' => DB::table('partner_stores')->selectRaw('user_id as uid, store_name as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'take_care_forms' => $simple('nursing_cases', 'user_id', 'form_submitted_at'),
            'campaign_answers' => $simple('product_campaign_dropshippers', 'user_id', 'answered_at'),
            'team_joins' => DB::table('users')->selectRaw('referred_by as uid, name as detail, referred_at as at')
                ->whereNotNull('referred_by')->whereBetween('referred_at', $between),
            'feed_activity' => $simple('feed_post_comments', 'user_id')->unionAll($simple('feed_post_reactions', 'user_id')),

            'hire_requests' => DB::table('freelance_hires')->selectRaw('dropshipper_id as uid, title as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'hire_messages' => $simple('freelance_hire_updates', 'user_id')->where('author_role', '!=', 'admin'),
            'sourcing_requests' => DB::table('partner_product_requirements')->selectRaw('partner_id as uid, product_name as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'marketer_partnerships' => $simple('marketer_clients', 'marketer_user_id', 'accepted_at'),
            'marketer_invites' => $simple('marketer_invitations', 'marketer_user_id'),
            'marketer_services' => $simple('marketer_services', 'user_id')->unionAll($simple('marketer_proofs', 'user_id')),
            // added_by holds the user id as text ('admin' on very old rows: nobody to name, left out).
            'products_added' => DB::table('products')->selectRaw('added_by + 0 as uid, name as detail, created_at as at')
                ->whereRaw('added_by + 0 > 0')->whereBetween('created_at', $between),
            // Placing an order writes the first status too: that one is not an update.
            'supplier_order_updates' => DB::table('order_status_histories as h')->join('orders as o', 'o.id', '=', 'h.order_id')
                ->selectRaw('h.changed_by as uid, o.order_number as detail, h.created_at as at')
                ->whereNotNull('h.changed_by')->whereColumn('h.changed_by', '!=', 'o.user_id')->whereBetween('h.created_at', $between),

            // One per chat per Dhaka day, however many messages they wrote.
            'whatsapp_chats' => DB::table('wa_messages as m')->join('wa_conversations as c', 'c.id', '=', 'm.conversation_id')
                ->selectRaw('MAX(c.user_id) as uid, MAX(c.profile_name) as detail, MIN(m.sent_at) as at')
                ->where('m.direction', 'in')->whereBetween('m.sent_at', $between)
                ->groupByRaw('m.conversation_id, '.($this->isSqlite() ? "date(m.sent_at, '+6 hours')" : 'DATE(DATE_ADD(m.sent_at, INTERVAL 6 HOUR))')),
            'payment_accounts' => $simple('user_bank_accounts', 'user_id'),

            'active_users' => DB::table('api_tokens')->selectRaw('user_id as uid, NULL as detail, last_used_at as at')
                ->whereBetween('last_used_at', $between)
                ->unionAll(
                    DB::table('activity_logs')->selectRaw('user_id as uid, NULL as detail, created_at as at')
                        ->where('action', ActivityLog::APP_ACTIVE)->whereBetween('created_at', $between)
                ),
            'logins' => $simple('login_success_logs', 'user_id')->where('login_type', 'login'),
            'login_wrong_password', 'login_unknown_account', 'login_blocked' => DB::table('login_errors')
                ->selectRaw('user_id as uid, '.($key === 'login_unknown_account' ? 'request_data' : 'message').' as detail, created_at as at')
                ->whereIn('message', $loginMessages[$key])
                ->whereBetween('created_at', $between),
            'password_changed' => $simple('password_change_logs', 'user_id')->where('change_type', 'self_change'),
            'password_reset' => DB::table('password_change_logs')->selectRaw('user_id as uid, change_type as detail, created_at as at')
                ->whereIn('change_type', ['otp_reset', 'admin_reset'])->whereBetween('created_at', $between),
            'registrations' => $simple('users', 'id'),

            'product_clicks' => $simple('product_clicks', 'clicked_by'),
            // Items leave cart_items when the order is placed, so every add is logged. Items from before the log still count.
            'cart_adds' => $logged(ActivityLog::CART_ADD)->unionAll(
                DB::table('cart_items')->join('carts', 'carts.id', '=', 'cart_items.cart_id')
                    ->selectRaw('carts.user_id as uid, NULL as detail, cart_items.created_at as at')
                    ->whereBetween('cart_items.created_at', $between)
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('activity_logs as l')
                        ->where('l.action', ActivityLog::CART_ADD)->whereColumn('l.created_at', '<=', 'cart_items.created_at'))
            ),
            'orders_placed' => $simple('orders', 'user_id'),
            'order_failed' => DB::table('order_error_logs')->selectRaw('user_id as uid, message as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'landing_pages_created' => $simple('reseller_product_pages', 'reseller_id'),
            'landing_page_orders' => $simple('landing_page_orders', 'reseller_id'),

            // A lead usually has no account yet: show its name and phone instead.
            // 'auto_inactive' leads are added by the nightly job for people who went quiet: a line of their own.
            'dropshipper_leads', 'supplier_leads', 'went_quiet' => DB::table('leads')
                ->selectRaw('user_id as uid, '.$this->joinColumns(['name', 'phone']).' as detail, created_at as at')
                ->where('role', $key === 'supplier_leads' ? 'supplier' : 'dropshipper')
                ->whereRaw("COALESCE(source, '') ".($key === 'went_quiet' ? '=' : '!=')." 'auto_inactive'")
                ->whereNull('deleted_at')
                ->whereBetween('created_at', $between),
            'ecommerce_leads' => DB::table('ecommerce_website_leads')->selectRaw('user_id as uid, lead_type as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'contact_clicks' => DB::table('activity_logs')->selectRaw('user_id as uid, subject as detail, created_at as at')
                ->where('action', ActivityLog::CONTACT_CLICK)->whereBetween('created_at', $between),
            'support_tickets' => DB::table('support_tickets')->selectRaw('user_id as uid, title as detail, created_at as at')
                ->whereBetween('created_at', $between),

            'kyc_uploads' => DB::table('documents_kyc')->selectRaw('user_id as uid, type as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'wallet_topups' => $simple('wallet_topups', 'user_id')->where('collected_outside', false), // those an admin recorded are not the dropshipper's work
            'withdraw_requests' => $simple('withdraw_requests', 'user_id'),
            default => null,
        };
    }

    /** "name · phone" in SQL, for MySQL (production) and SQLite (tests). */
    private function joinColumns(array $columns): string
    {
        if ($this->isSqlite()) {
            return implode(" || ' · ' || ", array_map(fn ($c) => "COALESCE({$c}, '')", $columns));
        }

        return "CONCAT_WS(' · ', ".implode(', ', $columns).')';
    }

    /** One of USER_TYPES for a source row (a.uid) joined to users as u. */
    private function typeExpression(): string
    {
        return "CASE WHEN a.uid IS NULL THEN 'guest' WHEN {$this->staffSql()} THEN 'admin'"
            ." WHEN LOWER(u.user_type) IN ('dropshipper', 'marketer', 'vendor') THEN LOWER(u.user_type)"
            ." WHEN LOWER(u.user_type) = 'supplier' THEN 'vendor' ELSE 'other' END";
    }

    /** True for our own team; needs users joined as u. */
    private function staffSql(): string
    {
        $roles = "'".implode("', '", self::STAFF_ROLES)."'";

        return "(LOWER(COALESCE(u.user_type, '')) IN ({$roles}) OR LOWER(COALESCE(u.role, '')) IN ({$roles}))";
    }

    private function formatDetail(string $key, ?string $detail): ?string
    {
        if ($detail === null || $detail === '') {
            return null;
        }

        if ($key === 'login_unknown_account') {
            $data = json_decode($detail, true);
            if (is_array($data)) {
                $data = $data['payload'] ?? $data;

                return (string) ($data['phone'] ?? $data['email'] ?? '');
            }
        }

        return mb_strimwidth($detail, 0, 160, '…');
    }
}
