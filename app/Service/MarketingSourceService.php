<?php

namespace App\Service;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin → Marketing Channels: which channel brings visitors, new dropshippers and orders.
 *
 * The website works out the channel from the link (?src=fb_comment&cmp=eid-offer), or from the site the
 * visitor came from (src/utils/marketingSource.js) and sends it with the visit and the registration.
 * A person's channel is the last tagged link they opened in the 30 days before registering. Without a
 * tagged link, their own answer to "where did you hear about us?" is used.
 */
class MarketingSourceService
{
    private const TZ = 'Asia/Dhaka';

    /** Same keys as CHANNELS in the website's src/utils/marketingSource.js. */
    public const CHANNELS = [
        'fb_post', 'fb_page', 'fb_comment', 'fb_ads', 'facebook', 'yt_video', 'yt_comment', 'youtube',
        'chatgpt_ads', 'chatgpt', 'whatsapp', 'google', 'referral', 'website', 'other',
    ];

    /** Dropshippers with no source: registered in the mobile app, or by an old copy of the website. */
    public const UNKNOWN = 'unknown';

    public static function isVisitor(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9-]{8,40}$/', $id) === 1;
    }

    public static function channel(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::CHANNELS, true) ? $value : null;
    }

    /** Only simple names, so a public endpoint cannot put arbitrary text in the admin panel. */
    private static function campaign(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[^\p{L}\p{M}\p{N} _.-]+/u', '', $value)), 0, 60) : '';
    }

    private static function host(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z0-9.-]{3,100}$/i', $value) ? strtolower($value) : null;
    }

    private static function page(mixed $value): ?string
    {
        $path = is_string($value) ? parse_url($value, PHP_URL_PATH) : null;

        return is_string($path) && preg_match('#^/[A-Za-z0-9/_-]*$#', $path) ? substr($path, 0, 100) : null;
    }

    /** One visit of someone without a login: one row per browser, channel, campaign and Dhaka day. */
    public function recordVisit(string $visitor, string $channel, array $data): void
    {
        DB::table('marketing_visits')->insertOrIgnore([
            'visitor' => $visitor,
            'channel' => $channel,
            'campaign' => self::campaign($data['campaign'] ?? null),
            'page' => self::page($data['page'] ?? null),
            'referrer' => self::host($data['referrer'] ?? null),
            'visited_on' => now(self::TZ)->toDateString(),
            'created_at' => now(),
        ]);
    }

    /** Never throws: a tracking problem must not stop a registration. */
    public function recordRegistration(User $user, mixed $source, mixed $heardFrom, bool $withSellerCode = false): void
    {
        try {
            $source = is_array($source) ? $source : [];
            $link = self::channel($source['channel'] ?? null);
            $heard = self::channel($heardFrom);
            if (!$link && !$heard && !$withSellerCode) {
                return;
            }
            $tagged = $link && $link !== 'website' && $link !== 'other' ? $link : null;
            $at = is_numeric($source['at'] ?? null) ? Carbon::createFromTimestampMs((int) $source['at']) : null;

            DB::table('user_sources')->insertOrIgnore([
                'user_id' => $user->id,
                'channel' => $tagged ?? $heard ?? ($withSellerCode ? 'referral' : $link),
                'link_channel' => $link,
                'heard_from' => $heard,
                'campaign' => self::campaign($source['campaign'] ?? null),
                'page' => self::page($source['page'] ?? null),
                'referrer' => self::host($source['referrer'] ?? null),
                'visited_at' => $at && $at->between(now()->subDays(60), now()->addDay()) ? $at : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Marketing source not saved: '.$e->getMessage(), ['user_id' => $user->id]);
        }
    }

    /**
     * Everyone who registered before counting started gets "website". They stay recognisable: no
     * link_channel and no heard_from. Later sign-ups without a source (mobile app) are left as not known.
     */
    public function tagOldDropshippers(): int
    {
        $started = DB::table('marketing_visits')->min('created_at') ?? now()->toDateTimeString();

        return DB::table('user_sources')->insertUsing(
            ['user_id', 'channel', 'created_at'],
            DB::table('users as u')->where('u.user_type', 'dropshipper')
                ->where(fn ($q) => $q->where('u.created_at', '<', $started)->orWhereNull('u.created_at'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('user_sources as s')->whereColumn('s.user_id', 'u.id'))
                ->select('u.id')->selectRaw('?, ?', ['website', now()->toDateTimeString()])
        );
    }

    /**
     * Visitors of the period, and the dropshippers who registered in it with what they did since then.
     * Days are Dhaka days, both included.
     */
    public function report(string $from, string $to): array
    {
        $start = Carbon::parse($from, self::TZ)->startOfDay()->utc();
        $end = Carbon::parse($to, self::TZ)->endOfDay()->utc();

        $visits = DB::table('marketing_visits')->whereBetween('visited_on', [$from, $to])
            ->select('visitor', 'channel', 'campaign')->distinct()->get();

        $delivered = implode(',', NursingService::DELIVERED_STATUSES);
        $people = DB::table('users as u')->where('u.user_type', 'dropshipper')->whereBetween('u.created_at', [$start, $end])
            ->leftJoin('user_sources as s', 's.user_id', '=', 'u.id')
            ->leftJoin('nursing_cases as n', 'n.user_id', '=', 'u.id')
            ->leftJoinSub(
                DB::table('orders')->where('created_at', '>=', $start)->groupBy('user_id')
                    ->selectRaw("user_id, COUNT(*) as orders, SUM(CASE WHEN status IN ({$delivered}) THEN 1 ELSE 0 END) as delivered"),
                'o', 'o.user_id', '=', 'u.id'
            )
            ->orderByDesc('u.id')
            ->get(['u.id', 'u.name', 'u.banned', 'u.created_at', 's.channel', 's.link_channel', 's.heard_from', 's.campaign',
                's.page', 'n.form_submitted_at', 'o.orders', 'o.delivered']);
        $people->each(function ($p) {
            $p->channel = $p->channel ?? self::UNKNOWN;
            $p->campaign = $p->campaign ?? '';
        });

        $line = fn ($visits, $people) => [
            'visitors' => $visits->pluck('visitor')->unique()->count(),
            'registered' => $people->count(),
            'by_answer' => $people->filter(fn ($p) => $p->heard_from && $p->channel === $p->heard_from && $p->link_channel !== $p->channel)->count(),
            // tagged as website afterwards (tagOldDropshippers), so no visit was ever counted for them
            'before_tracking' => $people->filter(fn ($p) => $p->channel === 'website' && !$p->link_channel && !$p->heard_from)->count(),
            'active' => $people->where('banned', 0)->count(),
            'take_care' => $people->whereNotNull('form_submitted_at')->count(),
            'ordered' => $people->filter(fn ($p) => $p->orders > 0)->count(),
            'got_delivery' => $people->filter(fn ($p) => $p->delivered > 0)->count(),
            'orders' => (int) $people->sum('orders'),
            'delivered_orders' => (int) $people->sum('delivered'),
        ];

        $visitsBy = $visits->groupBy('channel');
        $peopleBy = $people->groupBy('channel');
        $channels = collect([...self::CHANNELS, self::UNKNOWN])->map(function ($channel) use ($visitsBy, $peopleBy, $line) {
            $v = $visitsBy->get($channel, collect());
            $p = $peopleBy->get($channel, collect());
            $names = $v->pluck('campaign')->merge($p->pluck('campaign'))->filter()->unique();

            return ['channel' => $channel] + $line($v, $p) + [
                'campaigns' => $names->map(fn ($name) => ['campaign' => $name] + $line($v->where('campaign', $name), $p->where('campaign', $name)))
                    ->sortByDesc(fn ($c) => [$c['registered'], $c['visitors']])->take(30)->values()->all(),
            ];
        })->sortByDesc(fn ($c) => [$c['registered'], $c['visitors']])->values()->all();

        $since = DB::table('marketing_visits')->min('created_at');

        return [
            'from' => $from,
            'to' => $to,
            'tracking_since' => $since ? Carbon::parse($since, 'UTC')->setTimezone(self::TZ)->toDateString() : null,
            'total' => $line($visits, $people),
            'channels' => $channels,
            'people' => $people->take(100)->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'channel' => $p->channel, 'heard_from' => $p->heard_from,
                'link_channel' => $p->link_channel, 'campaign' => $p->campaign, 'page' => $p->page,
                'active' => !$p->banned, 'orders' => (int) $p->orders, 'delivered' => (int) $p->delivered,
                'registered_at' => Carbon::parse($p->created_at, 'UTC')->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
