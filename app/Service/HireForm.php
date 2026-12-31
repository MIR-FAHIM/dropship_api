<?php

namespace App\Service;

use App\Http\Controllers\AdExpertController;
use App\Models\FreelanceHire as Hire;
use App\Models\MarketerProfile;
use App\Models\PartnerProductRequirement as Sourcing;
use App\Models\Product;
use App\Models\ProductVideo;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The full hire form for ad experts: campaign, page, product, video, budget, experience.
 * Kept in freelance_hires.details. What an expert may see of it: forExpert().
 * dollar_rate, service_charge (৳) or service_charge_percent (% of the ad cost): only an admin can set them. What the dropshipper gives in this job, final; null: the expert's normal price.
 */
class HireForm
{
    public const CAMPAIGNS = ['purchase', 'message'];
    public const VIDEOS = ['product', 'link', 'needed']; // the product has one | the dropshipper's own link | must be made
    public const EXPERIENCE = ['none', 'little', 'regular'];

    /** Fields that lead to the dropshipper: the expert sees them only after accepting. */
    private const AFTER_ACCEPT = ['page_link', 'website_url', 'video_link'];

    /** Products a dropshipper can sell now. */
    public static function liveProducts(): Builder
    {
        return Product::query()->where('published', 1)->where('approved', 1)->whereHas('vendor', fn ($v) => $v->where('is_active', 1));
    }

    /**
     * Checks the form and returns only the known fields.
     * $expert: whose platforms and lowest budget count. An admin edits with $admin = true: only the budget is required
     * (older requests have no form at all), no lowest budget, and without $expert every platform.
     * $before: the saved form when an admin edits it; its product may have gone off sale since.
     *
     * @throws ValidationException
     */
    public static function validate(array $input, ?MarketerProfile $expert, int $dropshipperId, ?array $before = null, bool $admin = false): array
    {
        foreach (['page_link', 'website_url', 'video_link'] as $k) {
            $link = trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));
            $input[$k] = $link === '' ? null : (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $link) ? $link : "https://{$link}");
        }
        $must = $admin ? 'nullable' : 'required';
        $platforms = $expert || !$admin ? ($expert?->platforms ?: ['facebook']) : AdExpertController::PLATFORMS;
        $lowest = max(1, (float) $expert?->min_daily_budget_usd);
        $data = Validator::make($input, [
            'platform' => ['required', Rule::in($admin && $before ? [...$platforms, $before['platform']] : $platforms)],
            'campaign' => ['required', Rule::in(self::CAMPAIGNS)],
            'page_link' => [$must, 'url:http,https', 'max:300'],
            'website_url' => [...($admin ? [] : ['required_if:campaign,purchase']), 'nullable', 'url:http,https', 'max:300'],
            'category' => [$must, Rule::in(MarketerProfile::NICHES)],
            'product_id' => [...($admin ? [] : ['required_without:sourcing_id']), 'nullable', 'integer'],
            'sourcing_id' => ['nullable', 'integer'],
            'video' => [$must, Rule::in(self::VIDEOS)],
            'video_link' => [...($admin ? [] : ['required_if:video,link']), 'nullable', 'url:http,https', 'max:500'],
            'daily_budget_usd' => ['required', 'numeric', $admin ? 'min:0.01' : "min:{$lowest}", 'max:1000'],
            'days' => ['required', 'integer', 'min:1', 'max:90'],
            'experience' => [$must, Rule::in(self::EXPERIENCE)],
            'experience_note' => ['nullable', 'string', 'max:500'],
        ] + ($admin ? ['dollar_rate' => ['nullable', 'numeric', 'min:1', 'max:1000'], 'service_charge' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'service_charge_percent' => ['nullable', 'numeric', 'min:0', 'max:100']] : []), [
            'platform.in' => 'This expert does not work on that platform.',
            'page_link.required' => 'Give the link of your page.',
            'page_link.url' => 'The page link is not correct.',
            'website_url.required_if' => 'A website link is needed for a Purchase campaign.',
            'website_url.url' => 'The website link is not correct.',
            'product_id.required_without' => 'Choose a product, or one of your sourcing requests.',
            'video_link.required_if' => 'Give the link of your video.',
            'video_link.url' => 'The video link is not correct.',
            'daily_budget_usd.required' => 'Write the daily budget in dollars.',
            'daily_budget_usd.min' => $admin ? 'Write the daily budget in dollars.' : 'The lowest daily budget for this expert is $:min.',
            'days.required' => 'Write how many days the ads run.',
        ])->validate();

        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $sourcingId = !$productId && !empty($data['sourcing_id']) ? (int) $data['sourcing_id'] : null;
        $hasVideo = false;
        $name = null;
        if ($productId) {
            $same = $before && (int) ($before['product_id'] ?? 0) === $productId;
            $product = ($same ? Product::query() : self::liveProducts())->find($productId);
            if (!$product) {
                throw ValidationException::withMessages(['product_id' => ['This product is not on sale now. Choose another one.']]);
            }
            $name = $product->name;
            $hasVideo = self::hasVideo($product);
        } elseif ($sourcingId || !$admin) {
            $same = $before && (int) ($before['sourcing_id'] ?? 0) === $sourcingId;
            $request = Sourcing::where('partner_id', $dropshipperId)->where('requester_type', Sourcing::REQUESTER_DROPSHIPPER)
                ->when(!$same, fn ($q) => $q->whereNotIn('status', [Sourcing::STATUS_REJECTED, Sourcing::STATUS_WITHDRAWN]))->find($sourcingId);
            if (!$request) {
                throw ValidationException::withMessages(['sourcing_id' => ['Choose one of your open sourcing requests.']]);
            }
            $name = $request->product_name;
        }
        if (($data['video'] ?? null) === 'product' && !$hasVideo) {
            throw ValidationException::withMessages(['video' => ['This product has no video. Give a video link, or say that a video is needed.']]);
        }

        // The charge is in taka or in percent, never both.
        $charge = array_key_exists('service_charge', $input) || array_key_exists('service_charge_percent', $input) ? $data : $before;
        $percent = self::percent($charge);

        return [
            'platform' => $data['platform'],
            'campaign' => $data['campaign'],
            'page_link' => $data['page_link'] ?? null,
            'website_url' => $data['website_url'] ?? null,
            'category' => $data['category'] ?? null,
            'product_id' => $productId,
            'sourcing_id' => $sourcingId,
            'product_name' => $name,
            'video' => $data['video'] ?? null,
            'video_link' => ($data['video'] ?? null) === 'link' ? ($data['video_link'] ?? null) : null,
            'daily_budget_usd' => round((float) $data['daily_budget_usd'], 2),
            'days' => (int) $data['days'],
            'experience' => $data['experience'] ?? null,
            'experience_note' => trim((string) ($data['experience_note'] ?? '')) ?: null,
        ] + ($admin ? [
            'dollar_rate' => self::rate(array_key_exists('dollar_rate', $input) ? $data : $before),
            'service_charge' => $percent === null ? self::charge($charge) : null,
            'service_charge_percent' => $percent,
        ] : []);
    }

    /** The dollar rate an admin set for this job, or null: the expert's normal price. */
    public static function rate(?array $details): ?float
    {
        return isset($details['dollar_rate']) ? round((float) $details['dollar_rate'], 2) : null;
    }

    /** The service charge an admin set for this job (0 is a charge too), or null: the expert's normal one. */
    public static function charge(?array $details): ?float
    {
        return isset($details['service_charge']) ? round((float) $details['service_charge'], 2) : null;
    }

    /** The service charge of this job as a percent of its ad cost, or null. */
    public static function percent(?array $details): ?float
    {
        return isset($details['service_charge_percent']) ? round((float) $details['service_charge_percent'], 2) : null;
    }

    public static function hasVideo(Product $product): bool
    {
        return trim((string) $product->video_link) !== '' || $product->videos()->where('status', ProductVideo::STATUS_ACTIVE)->exists();
    }

    /** Total ad spend in dollars. */
    public static function totalUsd(?array $details): ?float
    {
        return $details ? round($details['daily_budget_usd'] * $details['days'], 2) : null;
    }

    /** Changed fields: [field => [old, new]]. */
    public static function diff(array $old, array $new): array
    {
        $changes = [];
        foreach ($new as $k => $v) {
            $was = $old[$k] ?? null;
            if ($was != $v || is_numeric($was) !== is_numeric($v)) { // empty and 0 are not the same
                $changes[$k] = [$was, $v];
            }
        }

        return $changes;
    }

    /** The form for the expert who has the job. Links to the dropshipper's page come after accepting; numbers and links in text are hidden. */
    public static function forExpert(?array $details, ExpertPublicText $text, bool $accepted): ?array
    {
        if (!$details) {
            return null;
        }
        $details['experience_note'] = $text->clean($details['experience_note'] ?? null) ?: null;
        if (!$accepted) {
            $details['has_website'] = !empty($details['website_url']);
            $details = array_diff_key($details, array_flip(self::AFTER_ACCEPT));
        }

        return array_diff_key($details, ['sourcing_id' => 1, 'dollar_rate' => 1, 'service_charge' => 1, 'service_charge_percent' => 1]); // they would show our markup
    }

    /** The product to advertise. Never who supplies it or what it costs us. */
    public static function product(?array $details, bool $full): ?array
    {
        if (!$details || (empty($details['product_id']) && empty($details['sourcing_id']))) {
            return null;
        }
        if (!empty($details['product_id'])) {
            $p = Product::with('primaryImage')->find($details['product_id']);
            if (!$p) {
                return ['id' => null, 'name' => $details['product_name'], 'image' => null];
            }
            $row = ['id' => $p->id, 'name' => $p->name, 'image' => $p->primaryImage?->url];
            if (!$full) {
                return $row;
            }
            $ids = $p->images()->orderBy('sort_order')->limit(12)->pluck('image')->filter()->all();
            $files = Upload::whereIn('id', array_filter($ids, 'is_numeric'))->get()->keyBy('id');
            $videos = $p->videos()->where('status', ProductVideo::STATUS_ACTIVE)->with(['upload', 'thumbnail'])->get()
                ->map(fn (ProductVideo $v) => ['url' => $v->video_url, 'thumbnail' => $v->thumbnail_url])->filter(fn ($v) => $v['url'])->values()->all();

            return $row + [
                'description' => $p->description,
                'images' => array_values(array_unique(array_filter(array_merge([$row['image']], array_map(fn ($id) => $files[$id]->url ?? null, $ids))))),
                'videos' => $videos ?: (trim((string) $p->video_link) !== '' ? [['url' => $p->video_link, 'thumbnail' => null]] : []),
            ];
        }
        $s = Sourcing::find($details['sourcing_id'] ?? 0);

        return ['id' => null, 'name' => $details['product_name'], 'image' => $s?->product_image, 'sourcing' => $s?->status];
    }

    /** Text the admin sends to the expert on WhatsApp: the work and the expert's own price, no contact of the dropshipper. */
    public static function whatsappText(Hire $hire, ExpertPublicText $text): string
    {
        $d = self::forExpert($hire->details, $text, false);
        $price = ExpertPricing::forExpert($hire->quote);
        $lines = ["*ResellerBrain: নতুন কাজ #{$hire->id}*", $hire->title];
        if ($d) {
            $usd = self::totalUsd($d);
            if ($d['product_name']) {
                $lines[] = 'প্রোডাক্ট: ' . $d['product_name'];
            }
            $lines[] = 'ক্যাম্পেইন: ' . ($d['campaign'] === 'purchase' ? 'পারচেজ' : 'মেসেজ') . ' (' . ucfirst($d['platform']) . ')';
            $lines[] = "বাজেট: \${$d['daily_budget_usd']} × {$d['days']} দিন = \${$usd}";
            if ($d['video']) {
                $lines[] = 'ভিডিও: ' . ($d['video'] === 'needed' ? 'বানাতে হবে' : 'আছে');
            }
            if ($price) {
                $e = ExpertPricing::estimate($price, $usd);
                $lines[] = "আপনার রেট: \$1 = ৳{$price['dollar_rate']}, সার্ভিস চার্জ ৳{$e['fee']}";
            }
        }
        $lines[] = 'বিস্তারিত: ' . $text->clean($hire->brief);
        $lines[] = 'কাজটি নিতে ResellerBrain → ফ্রিল্যান্স পেজে "গ্রহণ করুন" চাপুন।';

        return implode("\n", $lines);
    }
}
