<?php

namespace App\Service;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dropshipper-panel activity: storing events cheaply and reporting on them.
 * Tables: see the create_activity_events_tables migration.
 *
 *   ingest()          one bulk INSERT per batch the panel sends
 *   rollup()          raw rows of one Dhaka day -> daily totals / pages / users
 *   prune()           raw rows older than 90 days, per-user rows older than 12 months
 *   ensurePartitions() keeps monthly partitions ready ahead of time (MySQL)
 *   summary(), people(), pages(), funnel(), timeline()  for the admin screens
 */
class ActivityEventService
{
    public const TZ = 'Asia/Dhaka';
    public const RAW_DAYS = 90;
    public const USER_MONTHS = 12;
    public const MAX_BATCH = 50;
    public const MAX_PAGES = 2000; // safety cap for distinct page paths
    public const DEVICES = ['mobile' => 1, 'desktop' => 2, 'app' => 3];

    private const TYPES_CACHE = 'activity_event_types:v1';

    /* ================================================================ catalog */

    /** Inserts / updates activity_event_types from ActivityEventCatalog. Safe to run any time. */
    public function syncTypes(): int
    {
        $now = now();
        $rows = [];
        foreach (ActivityEventCatalog::TYPES as $code => [$section, $label]) {
            $rows[] = ['code' => $code, 'section' => $section, 'label_bn' => $label, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('activity_event_types')->upsert($rows, ['code'], ['section', 'label_bn', 'updated_at']);
        Cache::forget(self::TYPES_CACHE);

        return count($rows);
    }

    /** code => id for active types (cached 10 minutes). */
    public function typeIds(): array
    {
        return Cache::remember(self::TYPES_CACHE, 600, fn () => DB::table('activity_event_types')
            ->where('is_active', true)->pluck('id', 'code')->map(fn ($id) => (int) $id)->all());
    }

    /** id => [code, section, label] for every type (for reports). */
    public function typeInfo(): array
    {
        return DB::table('activity_event_types')->get(['id', 'code', 'section', 'label_bn', 'is_active'])
            ->keyBy('id')->map(fn ($t) => ['code' => $t->code, 'section' => $t->section, 'label' => $t->label_bn, 'active' => (bool) $t->is_active])
            ->all();
    }

    /** "/app/productdetails/683?x=1" -> "/app/productdetails/:id". Only panel pages are kept. */
    public static function normalizePath(?string $path): ?string
    {
        $path = (string) parse_url((string) $path, PHP_URL_PATH);
        $path = '/' . trim($path, '/');
        if (!str_starts_with($path, '/app')) {
            return null;
        }
        $parts = array_map(
            fn ($p) => preg_match('/^(\d+|[0-9a-f]{8}-[0-9a-f-]{27,}|[A-Za-z0-9_-]{24,})$/i', $p) ? ':id' : $p,
            explode('/', $path)
        );

        return mb_substr(strtolower(implode('/', $parts)), 0, 120);
    }

    public function pageId(?string $path): ?int
    {
        $path = self::normalizePath($path);
        if ($path === null) {
            return null;
        }

        return Cache::rememberForever('activity_page:' . md5($path), function () use ($path) {
            $id = DB::table('activity_pages')->where('path', $path)->value('id');
            if ($id) {
                return (int) $id;
            }
            if (DB::table('activity_pages')->count() >= self::MAX_PAGES) {
                return null;
            }
            DB::table('activity_pages')->insertOrIgnore(['path' => $path, 'created_at' => now()]);

            return (int) DB::table('activity_pages')->where('path', $path)->value('id') ?: null;
        });
    }

    /* ================================================================ ingest */

    /**
     * Saves a batch from the panel with one INSERT. Unknown codes and bad rows are skipped.
     * Each event: e = code, p = page path, s = subject id, v = value, a = age in ms (how long ago it happened).
     *
     * @return int rows saved
     */
    public function ingest(User $user, array $events, ?string $device): int
    {
        $types = $this->typeIds();
        $deviceId = self::DEVICES[$device] ?? 0;
        $now = now(); // UTC
        $rows = [];

        foreach (array_slice($events, 0, self::MAX_BATCH) as $event) {
            if (!is_array($event)) {
                continue;
            }
            $typeId = $types[(string) ($event['e'] ?? '')] ?? null;
            if (!$typeId) {
                continue;
            }
            $ageMs = max(0, min((int) ($event['a'] ?? 0), 15 * 60 * 1000)); // at most 15 min back
            $subject = isset($event['s']) && is_numeric($event['s']) && (int) $event['s'] > 0 ? min((int) $event['s'], 4294967295) : null;
            $value = isset($event['v']) && $event['v'] !== '' ? mb_substr(trim((string) $event['v']), 0, 80) : null;

            $rows[] = [
                'created_at' => $now->copy()->subMilliseconds($ageMs)->format('Y-m-d H:i:s'),
                'user_id' => $user->id,
                'event_type_id' => $typeId,
                'page_id' => $this->pageId($event['p'] ?? null),
                'subject_id' => $subject,
                'value' => $value,
                'device' => $deviceId,
            ];
        }

        if ($rows) {
            try {
                DB::table('activity_events')->insert($rows);
            } catch (\Throwable $e) {
                Log::warning('Activity events insert failed: ' . $e->getMessage());

                return 0;
            }
        }

        return count($rows);
    }

    /** One action the server itself saw. Never throws: the log must not break what the dropshipper is doing. */
    public function record(User $user, string $code, ?string $value = null): void
    {
        try {
            if ($typeId = $this->typeIdForServer($code)) {
                $this->insertServerEvent($user, $typeId, $value);
            }
        } catch (\Throwable $e) {
            Log::warning("Activity event {$code} not saved: " . $e->getMessage());
        }
    }

    /** Same, but at most once per Dhaka day for each dropshipper. */
    public function recordOncePerDay(User $user, string $code): void
    {
        try {
            $day = now(self::TZ)->toDateString();
            if (!Cache::add("activity_once:{$code}:{$user->id}:{$day}", 1, now(self::TZ)->endOfDay())) {
                return;
            }
            $typeId = $this->typeIdForServer($code);
            // The cache can be cleared during the day, so the table has the last word.
            if ($typeId && !DB::table('activity_events')->where('user_id', $user->id)->where('event_type_id', $typeId)
                ->where('created_at', '>=', $this->dayBounds($day)[0])->exists()) {
                $this->insertServerEvent($user, $typeId, null);
            }
        } catch (\Throwable $e) {
            Log::warning("Activity event {$code} not saved: " . $e->getMessage());
        }
    }

    /** A code that is new in the catalog is added right away instead of waiting for the nightly sync. */
    private function typeIdForServer(string $code): ?int
    {
        $id = $this->typeIds()[$code] ?? null;
        if (!$id && isset(ActivityEventCatalog::TYPES[$code]) && !$this->typeIdAny($code)) {
            $this->syncTypes();
            $id = $this->typeIds()[$code] ?? null;
        }

        return $id;
    }

    private function insertServerEvent(User $user, int $typeId, ?string $value): void
    {
        DB::table('activity_events')->insert([
            'created_at' => now()->format('Y-m-d H:i:s'), 'user_id' => $user->id, 'event_type_id' => $typeId,
            'page_id' => null, 'subject_id' => null, 'value' => $value === null ? null : mb_substr($value, 0, 80), 'device' => 0,
        ]);
    }

    /* ================================================================ rollups */

    /** UTC bounds of one Dhaka day. */
    private function dayBounds(string $day): array
    {
        $start = Carbon::parse($day, self::TZ)->startOfDay();

        return [$start->copy()->utc()->format('Y-m-d H:i:s'), $start->copy()->addDay()->utc()->format('Y-m-d H:i:s')];
    }

    /** Rebuilds the three summary tables for one Dhaka day from the raw rows. Safe to repeat. */
    public function rollup(string $day): void
    {
        $day = Carbon::parse($day, self::TZ)->toDateString();
        [$from, $to] = $this->dayBounds($day);
        $pageViewId = $this->typeIds()[ActivityEventCatalog::PAGE_VIEW] ?? 0;

        DB::transaction(function () use ($day, $from, $to, $pageViewId) {
            DB::table('activity_daily_totals')->where('day', $day)->delete();
            DB::insert(
                'INSERT INTO activity_daily_totals (day, event_type_id, events, unique_users)
                 SELECT ?, event_type_id, COUNT(*), COUNT(DISTINCT user_id) FROM activity_events
                 WHERE created_at >= ? AND created_at < ? GROUP BY event_type_id',
                [$day, $from, $to]
            );

            DB::table('activity_daily_pages')->where('day', $day)->delete();
            DB::insert(
                'INSERT INTO activity_daily_pages (day, page_id, views, visitors)
                 SELECT ?, page_id, COUNT(*), COUNT(DISTINCT user_id) FROM activity_events
                 WHERE event_type_id = ? AND page_id IS NOT NULL AND created_at >= ? AND created_at < ? GROUP BY page_id',
                [$day, $pageViewId, $from, $to]
            );

            DB::table('activity_daily_users')->where('day', $day)->delete();
            DB::insert(
                'INSERT INTO activity_daily_users (day, user_id, event_type_id, count)
                 SELECT ?, user_id, event_type_id, COUNT(*) FROM activity_events
                 WHERE created_at >= ? AND created_at < ? GROUP BY user_id, event_type_id',
                [$day, $from, $to]
            );
        });

        if ($day === now(self::TZ)->toDateString()) {
            Cache::put('activity_rollup_today_at', now()->toIso8601String(), 86400);
        }
    }

    /** Today again (the report calls this at most once a minute). */
    public function refreshToday(): ?string
    {
        $lock = Cache::lock('activity_rollup_today', 60);
        if ($lock->get()) {
            $this->rollup(now(self::TZ)->toDateString());
        }

        return Cache::get('activity_rollup_today_at');
    }

    /* ================================================================ retention */

    /** Raw rows older than 90 days, per-user rows older than 12 months. Returns what was removed. */
    public function prune(): array
    {
        $rawCutoff = now()->subDays(self::RAW_DAYS);
        $droppedPartitions = [];

        if ($this->isPartitioned()) {
            foreach ($this->partitions() as $name => $lessThan) {
                // pYYYYMM holds that month; drop it when the whole month is past the cutoff.
                if ($lessThan !== null && Carbon::parse($lessThan, 'UTC')->lte($rawCutoff)) {
                    DB::statement("ALTER TABLE activity_events DROP PARTITION {$name}");
                    $droppedPartitions[] = $name;
                }
            }
        }

        // The rest of the oldest month (or everything, without partitions): small batches.
        $rawDeleted = $this->deleteInBatches('activity_events', 'created_at', $rawCutoff->format('Y-m-d H:i:s'));
        $userDeleted = $this->deleteInBatches('activity_daily_users', 'day', now(self::TZ)->subMonths(self::USER_MONTHS)->toDateString());

        return ['partitions_dropped' => $droppedPartitions, 'raw_deleted' => $rawDeleted, 'daily_user_rows_deleted' => $userDeleted];
    }

    /** DELETE ... LIMIT in a loop, so a big cleanup never locks the table for long. */
    private function deleteInBatches(string $table, string $column, string $before, int $batch = 5000): int
    {
        $total = 0;
        do {
            $deleted = DB::table($table)->where($column, '<', $before)->limit($batch)->delete();
            $total += $deleted;
        } while ($deleted >= $batch && $total < 5_000_000);

        return $total;
    }

    /* ================================================================ partitions (MySQL) */

    /** PARTITION BY clause for the migration: this month, the next 2 months, then a catch-all. */
    public static function initialPartitionSql(): string
    {
        $parts = [];
        $month = now()->startOfMonth();
        for ($i = 0; $i < 3; $i++) {
            $m = $month->copy()->addMonths($i);
            $parts[] = sprintf("PARTITION p%s VALUES LESS THAN (TO_DAYS('%s'))", $m->format('Ym'), $m->copy()->addMonth()->toDateString());
        }
        $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';

        return 'ALTER TABLE activity_events PARTITION BY RANGE (TO_DAYS(created_at)) (' . implode(', ', $parts) . ')';
    }

    public function isPartitioned(): bool
    {
        return DB::getDriverName() === 'mysql' && count($this->partitions()) > 0;
    }

    /** name => first day after the partition ("2027-01-01"), null for pmax. */
    private function partitions(): array
    {
        if (DB::getDriverName() !== 'mysql') {
            return [];
        }
        $rows = DB::select(
            "SELECT PARTITION_NAME AS name, PARTITION_DESCRIPTION AS descr FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_events' AND PARTITION_NAME IS NOT NULL
             ORDER BY PARTITION_ORDINAL_POSITION"
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r->name] = preg_match('/^p(\d{4})(\d{2})$/', $r->name, $m)
                ? Carbon::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC')->addMonth()->toDateString()
                : null;
        }

        return $out;
    }

    /** Makes sure partitions exist for this month and the next $ahead months. */
    public function ensurePartitions(int $ahead = 2): array
    {
        if (!$this->isPartitioned()) {
            return [];
        }
        $existing = array_keys($this->partitions());
        $added = [];
        for ($i = 0; $i <= $ahead; $i++) {
            $m = now()->startOfMonth()->addMonths($i);
            $name = 'p' . $m->format('Ym');
            if (in_array($name, $existing, true)) {
                continue;
            }
            DB::statement(sprintf(
                "ALTER TABLE activity_events REORGANIZE PARTITION pmax INTO (PARTITION %s VALUES LESS THAN (TO_DAYS('%s')), PARTITION pmax VALUES LESS THAN MAXVALUE)",
                $name,
                $m->copy()->addMonth()->toDateString()
            ));
            $added[] = $name;
        }

        return $added;
    }

    /* ================================================================ reports */

    /** Dhaka date range for day / week (Sat-Fri) / month / custom from-to. */
    public function range(string $period, ?string $date = null, ?string $from = null, ?string $to = null): array
    {
        if ($period === 'custom' && $from && $to) {
            $start = Carbon::parse($from, self::TZ)->startOfDay();
            $end = Carbon::parse($to, self::TZ)->endOfDay();
            if ($end->lt($start)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }
            if ($start->diffInDays($end) > 366) {
                $start = $end->copy()->subDays(366)->startOfDay();
            }
        } else {
            $r = app(ActivityReportService::class)->range(in_array($period, ['day', 'week', 'month'], true) ? $period : 'day', $date);
            [$start, $end] = [$r['from'], $r['period_end']];
            $period = $r['period'];
        }

        return ['period' => $period, 'from' => $start, 'to' => $end, 'from_day' => $start->toDateString(), 'to_day' => $end->toDateString()];
    }

    /** Every action with its count and unique dropshippers in the range. */
    public function summary(array $range): array
    {
        $types = $this->typeInfo();
        $events = DB::table('activity_daily_totals')->whereBetween('day', [$range['from_day'], $range['to_day']])
            ->groupBy('event_type_id')->selectRaw('event_type_id, SUM(events) AS events')->pluck('events', 'event_type_id');
        $users = DB::table('activity_daily_users')->whereBetween('day', [$range['from_day'], $range['to_day']])
            ->groupBy('event_type_id')->selectRaw('event_type_id, COUNT(DISTINCT user_id) AS users')->pluck('users', 'event_type_id');

        $lines = [];
        foreach ($types as $id => $t) {
            $lines[] = [
                'code' => $t['code'],
                'section' => $t['section'],
                'label' => $t['label'],
                'events' => (int) ($events[$id] ?? 0),
                'users' => (int) ($users[$id] ?? 0),
            ];
        }
        usort($lines, fn ($a, $b) => [$a['section'], -$a['events']] <=> [$b['section'], -$b['events']]);

        $activeUsers = (int) DB::table('activity_daily_users')->whereBetween('day', [$range['from_day'], $range['to_day']])
            ->distinct()->count('user_id');

        return ['lines' => $lines, 'active_users' => $activeUsers, 'sections' => ActivityEventCatalog::SECTIONS];
    }

    /** Events per day for one action (or all), for the trend chart. */
    public function trend(array $range, ?string $code = null): array
    {
        $q = DB::table('activity_daily_totals')->whereBetween('day', [$range['from_day'], $range['to_day']]);
        if ($code) {
            $q->where('event_type_id', $this->typeIdAny($code) ?? 0);
        }

        return $q->groupBy('day')->orderBy('day')->selectRaw('day, SUM(events) AS events')->get()
            ->map(fn ($r) => ['day' => (string) $r->day, 'events' => (int) $r->events])->all();
    }

    /** Who did one action: busiest first. */
    public function people(array $range, string $code, int $limit = 200): array
    {
        $typeId = $this->typeIdAny($code);
        if (!$typeId) {
            return [];
        }

        return DB::table('activity_daily_users as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.event_type_id', $typeId)
            ->whereBetween('d.day', [$range['from_day'], $range['to_day']])
            ->groupBy('d.user_id', 'u.name', 'u.phone', 'u.user_type')
            ->selectRaw('d.user_id, u.name, u.phone, u.user_type, SUM(d.count) AS events, COUNT(DISTINCT d.day) AS days, MAX(d.day) AS last_day')
            ->orderByDesc('events')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => [
                'user_id' => (int) $r->user_id, 'name' => $r->name, 'phone' => $r->phone, 'user_type' => $r->user_type,
                'events' => (int) $r->events, 'days' => (int) $r->days, 'last_day' => (string) $r->last_day,
            ])->all();
    }

    /** Most visited pages. "visitors" adds up each day's distinct visitors. */
    public function pages(array $range, int $limit = 60): array
    {
        return DB::table('activity_daily_pages as d')
            ->join('activity_pages as p', 'p.id', '=', 'd.page_id')
            ->whereBetween('d.day', [$range['from_day'], $range['to_day']])
            ->groupBy('d.page_id', 'p.path')
            ->selectRaw('p.path, SUM(d.views) AS views, SUM(d.visitors) AS visitors')
            ->orderByDesc('views')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['path' => $r->path, 'views' => (int) $r->views, 'visitors' => (int) $r->visitors])->all();
    }

    /**
     * Unique dropshippers at each step: opened a product -> downloaded assets -> added to cart -> ordered.
     * Steps 1, 3 and 4 come from their own tables (product_clicks, cart_items, orders).
     */
    public function funnel(array $range): array
    {
        $report = app(ActivityReportService::class);
        $dropshipperIds = fn ($source) => $source
            ? (int) DB::query()->fromSub($source, 'a')->join('users as u', 'u.id', '=', 'a.uid')
                ->whereIn('u.user_type', ['dropshipper', 'seller'])->distinct()->count('a.uid')
            : 0;

        $downloadId = $this->typeIdAny('product.download_assets');
        $downloads = $downloadId ? (int) DB::table('activity_daily_users')->where('event_type_id', $downloadId)
            ->whereBetween('day', [$range['from_day'], $range['to_day']])->distinct()->count('user_id') : 0;

        return [
            ['key' => 'product_opened', 'label' => 'প্রোডাক্ট খুলেছেন', 'users' => $dropshipperIds($report->source('product_clicks', $range['from'], $range['to']))],
            ['key' => 'assets_downloaded', 'label' => 'ছবি/অ্যাসেট ডাউনলোড করেছেন', 'users' => $downloads],
            ['key' => 'added_to_cart', 'label' => 'কার্টে যোগ করেছেন', 'users' => $dropshipperIds($report->source('cart_adds', $range['from'], $range['to']))],
            ['key' => 'ordered', 'label' => 'অর্ডার করেছেন', 'users' => $dropshipperIds($report->source('orders_placed', $range['from'], $range['to']))],
        ];
    }

    /**
     * One dropshipper's recent actions (raw, last 90 days), newest first, plus a 30-day summary.
     * Page with before_at + before_id from the last row.
     */
    public function timeline(int $userId, ?string $beforeAt = null, ?int $beforeId = null, int $limit = 100): array
    {
        $types = $this->typeInfo();
        $q = DB::table('activity_events as e')
            ->leftJoin('activity_pages as p', 'p.id', '=', 'e.page_id')
            ->where('e.user_id', $userId)
            ->where('e.created_at', '>=', now()->subDays(self::RAW_DAYS)->format('Y-m-d H:i:s'));
        if ($beforeAt && $beforeId) {
            $at = Carbon::parse($beforeAt)->utc()->format('Y-m-d H:i:s');
            $q->where(fn ($w) => $w->where('e.created_at', '<', $at)->orWhere(fn ($x) => $x->where('e.created_at', $at)->where('e.id', '<', $beforeId)));
        }
        $rows = $q->orderByDesc('e.created_at')->orderByDesc('e.id')->limit($limit + 1)
            ->get(['e.id', 'e.created_at', 'e.event_type_id', 'e.subject_id', 'e.value', 'e.device', 'p.path']);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        // Product names for product-related rows.
        $productIds = $rows->filter(fn ($r) => $r->subject_id && (
            str_starts_with((string) ($types[$r->event_type_id]['code'] ?? ''), 'product.')
            || in_array(explode('.', (string) ($types[$r->event_type_id]['code'] ?? ''))[0], ['social', 'qa', 'facebook'], true)
            || str_contains((string) $r->path, 'productdetails')
        ))->pluck('subject_id')->unique()->all();
        $products = $productIds ? DB::table('products')->whereIn('id', $productIds)->pluck('name', 'id') : collect();

        $devices = array_flip(self::DEVICES);
        $items = $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'at' => Carbon::parse($r->created_at, 'UTC')->toIso8601String(),
            'code' => $types[$r->event_type_id]['code'] ?? 'unknown',
            'label' => $types[$r->event_type_id]['label'] ?? 'unknown',
            'section' => $types[$r->event_type_id]['section'] ?? 'other',
            'page' => $r->path,
            'subject_id' => $r->subject_id ? (int) $r->subject_id : null,
            'product_name' => $r->subject_id ? ($products[$r->subject_id] ?? null) : null,
            'value' => $r->value,
            'device' => $devices[(int) $r->device] ?? null,
        ])->values()->all();

        $since = now(self::TZ)->subDays(29)->toDateString();
        $top = DB::table('activity_daily_users')->where('user_id', $userId)->where('day', '>=', $since)
            ->groupBy('event_type_id')->selectRaw('event_type_id, SUM(count) AS events')->orderByDesc('events')->limit(12)->get()
            ->map(fn ($r) => ['code' => $types[$r->event_type_id]['code'] ?? '', 'label' => $types[$r->event_type_id]['label'] ?? '', 'events' => (int) $r->events])->all();
        $activeDays = (int) DB::table('activity_daily_users')->where('user_id', $userId)->where('day', '>=', $since)->distinct()->count('day');
        $lastSeen = DB::table('activity_events')->where('user_id', $userId)->max('created_at');

        return [
            'items' => $items,
            'has_more' => $hasMore,
            'summary_30d' => ['active_days' => $activeDays, 'top' => $top],
            'last_seen' => $lastSeen ? Carbon::parse($lastSeen, 'UTC')->toIso8601String() : null,
        ];
    }

    /** Type id by code, including switched-off types (reports still show their history). */
    private function typeIdAny(string $code): ?int
    {
        $id = DB::table('activity_event_types')->where('code', $code)->value('id');

        return $id ? (int) $id : null;
    }
}
