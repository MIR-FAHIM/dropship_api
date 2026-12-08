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
 * Most activities are counted from the table that already stores them
 * (orders, carts, logins, leads ...). Only daily app use and "contact us"
 * clicks come from activity_logs. Every source query returns three columns:
 *   uid    - the user who did it (NULL = guest / unknown account)
 *   detail - optional text shown in the "who" list (failed login identifier, error message)
 *   at     - when it happened (UTC, like every timestamp in this database)
 */
class ActivityReportService
{
    public const TZ = 'Asia/Dhaka';
    public const PERIODS = ['day', 'week', 'month'];
    public const USER_TYPES = ['dropshipper', 'marketer', 'vendor', 'admin', 'guest', 'other'];

    /**
     * Report lines in display order. measure: 'users' = count distinct people,
     * 'events' = count every row (each line also returns the other number).
     */
    public function definitions(): array
    {
        return [
            // Sign-in & accounts
            'active_users' => ['section' => 'access', 'measure' => 'users', 'tables' => ['api_tokens', 'activity_logs']],
            'logins' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_success_logs']],
            'login_wrong_password' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_errors']],
            'login_unknown_account' => ['section' => 'access', 'measure' => 'events', 'tables' => ['login_errors']],
            'login_blocked' => ['section' => 'access', 'measure' => 'users', 'tables' => ['login_errors']],
            'password_changed' => ['section' => 'access', 'measure' => 'users', 'tables' => ['password_change_logs']],
            'password_reset' => ['section' => 'access', 'measure' => 'users', 'tables' => ['password_change_logs']],
            'registrations' => ['section' => 'access', 'measure' => 'users', 'tables' => ['users']],

            // Shopping & orders
            'product_clicks' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['product_clicks']],
            'cart_adds' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['cart_items', 'carts']],
            'orders_placed' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['orders']],
            'order_failed' => ['section' => 'orders', 'measure' => 'users', 'tables' => ['order_error_logs']],
            'landing_pages_created' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['reseller_product_pages']],
            'landing_page_orders' => ['section' => 'orders', 'measure' => 'events', 'tables' => ['landing_page_orders']],

            // Leads & contact
            'dropshipper_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['leads']],
            'supplier_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['leads']],
            'ecommerce_leads' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['ecommerce_website_leads']],
            'contact_clicks' => ['section' => 'leads', 'measure' => 'users', 'tables' => ['activity_logs']],
            'support_tickets' => ['section' => 'leads', 'measure' => 'events', 'tables' => ['support_tickets']],

            // Money & KYC
            'kyc_uploads' => ['section' => 'money', 'measure' => 'users', 'tables' => ['documents_kyc']],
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

    public function report(string $period, ?string $date = null): array
    {
        $range = $this->range($period, $date);
        $lines = [];

        foreach ($this->definitions() as $key => $def) {
            $line = ['key' => $key, 'section' => $def['section'], 'measure' => $def['measure'], 'events' => 0, 'users' => 0, 'by_type' => []];

            $base = $this->source($key, $range['from'], $range['to']);
            if ($base) {
                $typeExpr = $this->typeExpression();
                $rows = DB::query()->fromSub($base, 'a')
                    ->leftJoin('users as u', 'u.id', '=', 'a.uid')
                    ->selectRaw("{$typeExpr} as utype, COUNT(*) as events, COUNT(DISTINCT a.uid) as users")
                    ->groupByRaw($typeExpr)
                    ->get();

                foreach ($rows as $row) {
                    $type = $this->normalizeType($row->utype);
                    $line['by_type'][$type]['events'] = ($line['by_type'][$type]['events'] ?? 0) + (int) $row->events;
                    $line['by_type'][$type]['users'] = ($line['by_type'][$type]['users'] ?? 0) + (int) $row->users;
                    $line['events'] += (int) $row->events;
                    $line['users'] += (int) $row->users;
                }

                // "users" for the guest bucket is 0 (no account); keep events as the count there.
            }

            $lines[] = $line;
        }

        return [
            'period' => $range['period'],
            'timezone' => self::TZ,
            'from' => $range['from']->toIso8601String(),
            'to' => $range['to']->toIso8601String(),
            'period_end' => $range['period_end']->toIso8601String(),
            'lines' => $lines,
        ];
    }

    /**
     * Who did one activity in the period: one row per user (or per failed
     * identifier for unknown accounts), busiest first.
     */
    public function people(string $key, string $period, ?string $date = null, ?string $userType = null, int $limit = 200): array
    {
        $range = $this->range($period, $date);
        $base = $this->source($key, $range['from'], $range['to']);
        if (!$base) {
            return ['key' => $key, 'rows' => [], 'truncated' => false];
        }

        // Group known users by id; rows without a user by their detail (e.g. the phone tried).
        $grouped = DB::query()->fromSub(
            DB::query()->fromSub($base, 'b')->selectRaw('b.uid, b.detail, b.at, CASE WHEN b.uid IS NULL THEN b.detail ELSE NULL END as gkey'),
            'a'
        )
            ->leftJoin('users as u', 'u.id', '=', 'a.uid')
            ->selectRaw('a.uid, a.gkey, COUNT(*) as times, MAX(a.at) as last_at, MAX(a.detail) as detail, MAX(u.name) as name, MAX(u.phone) as phone, MAX(u.email) as email, MAX(u.user_type) as user_type')
            ->groupBy('a.uid', 'a.gkey')
            ->orderByDesc('times')
            ->orderByDesc('last_at');

        if ($userType) {
            if ($userType === 'guest') {
                $grouped->whereNull('a.uid');
            } elseif ($userType === 'other') {
                $grouped->whereNotNull('a.uid')->where(function ($q) {
                    $q->whereNull('u.user_type')->orWhereNotIn('u.user_type', ['dropshipper', 'marketer', 'vendor', 'admin']);
                });
            } else {
                $grouped->where('u.user_type', $userType);
            }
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
                'user_type' => $r->uid === null ? 'guest' : $this->normalizeType($r->user_type),
                'times' => (int) $r->times,
                'last_at' => $r->last_at ? Carbon::parse($r->last_at, 'UTC')->setTimezone(self::TZ)->toIso8601String() : null,
                'detail' => $this->formatDetail($key, $r->detail),
            ])->values()->all(),
        ];
    }

    /** Source query for one activity, or null when its table is missing. */
    public function source(string $key, Carbon $from, Carbon $to): ?Builder
    {
        $def = $this->definitions()[$key] ?? null;
        if (!$def) {
            return null;
        }
        foreach ($def['tables'] as $table) {
            if (!Schema::hasTable($table)) {
                return null;
            }
        }

        // DB timestamps are UTC (app timezone): compare in UTC.
        $between = [$from->copy()->setTimezone('UTC'), $to->copy()->setTimezone('UTC')];
        $simple = fn (string $table, string $userCol, string $atCol = 'created_at') => DB::table($table)
            ->selectRaw("{$userCol} as uid, NULL as detail, {$atCol} as at")
            ->whereBetween($atCol, $between);

        $loginMessages = [
            'login_wrong_password' => ['Incorrect password'],
            'login_unknown_account' => ['No account found for this email address', 'No account found for this phone number'],
            'login_blocked' => ['Account inactive or banned', 'Partner application pending', 'Partner application rejected'],
        ];

        return match ($key) {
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
            'cart_adds' => DB::table('cart_items')->join('carts', 'carts.id', '=', 'cart_items.cart_id')
                ->selectRaw('carts.user_id as uid, NULL as detail, cart_items.created_at as at')
                ->whereBetween('cart_items.created_at', $between),
            'orders_placed' => $simple('orders', 'user_id'),
            'order_failed' => DB::table('order_error_logs')->selectRaw('user_id as uid, message as detail, created_at as at')
                ->whereBetween('created_at', $between),
            'landing_pages_created' => $simple('reseller_product_pages', 'reseller_id'),
            'landing_page_orders' => $simple('landing_page_orders', 'reseller_id'),

            // A lead usually has no account yet: show its name and phone instead.
            'dropshipper_leads', 'supplier_leads' => DB::table('leads')
                ->selectRaw('user_id as uid, '.$this->joinColumns(['name', 'phone']).' as detail, created_at as at')
                ->where('role', $key === 'dropshipper_leads' ? 'dropshipper' : 'supplier')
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
            'wallet_topups' => $simple('wallet_topups', 'user_id'),
            'withdraw_requests' => $simple('withdraw_requests', 'user_id'),
            default => null,
        };
    }

    /** "name · phone" in SQL, for MySQL (production) and SQLite (tests). */
    private function joinColumns(array $columns): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return implode(" || ' · ' || ", array_map(fn ($c) => "COALESCE({$c}, '')", $columns));
        }

        return "CONCAT_WS(' · ', ".implode(', ', $columns).')';
    }

    private function typeExpression(): string
    {
        return "COALESCE(u.user_type, CASE WHEN a.uid IS NULL THEN 'guest' ELSE 'other' END)";
    }

    private function normalizeType(?string $type): string
    {
        $type = strtolower(trim((string) $type));
        if ($type === '') {
            return 'other';
        }
        if ($type === 'supplier') {
            return 'vendor';
        }

        return in_array($type, self::USER_TYPES, true) ? $type : 'other';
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
