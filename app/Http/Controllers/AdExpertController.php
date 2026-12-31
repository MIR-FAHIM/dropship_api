<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ActForExpert;
use App\Models\AppSetting;
use App\Models\FreelanceHire as Hire;
use App\Models\MarketerDocument;
use App\Models\MarketerProfile as Profile;
use App\Models\MarketerProof as Proof;
use App\Models\MarketerService;
use App\Models\SafeAccessLog;
use App\Models\User;
use App\Service\ExpertPricing;
use App\Service\ExpertPublicText;
use App\Service\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hire Experts → ad experts.
 *  - The ad marketer fills in the profile (first name, experience, platforms, charge, dollar rate) and uploads screenshots.
 *  - An admin checks each screenshot, sets the checked ad spend and ResellerBrain's markup.
 *  - A dropshipper sees the first name, the level the admin set, approved screenshots and the final price.
 *    Never the business name, contact, base rate or markup.
 */
class AdExpertController extends Controller
{
    public const PLATFORMS = ['facebook', 'google', 'tiktok', 'youtube'];
    public const TRACKING = ['pixel', 'capi', 'server_side'];
    public const CAPABILITIES = ['product_angle', 'creative_strategy', 'funnel', 'tracking', 'retargeting', 'full_plan'];

    private const DETAILS = ['display_name', 'experience_years', 'platforms', 'tracking', 'capabilities', 'niche', 'campaign_type',
        'base_dollar_rate', 'min_daily_budget_usd', 'launch_hours_min', 'launch_hours_max', 'scaling_note'];

    /** The service charge of the expert's jobs is ResellerBrain's: only admins see and set it. */
    private const CHARGE = ['fee_model', 'fee_flat', 'fee_slabs'];

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /* ======================= Marketer ======================= */

    /** GET /marketer/freelance/ad-profile */
    public function mine(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $p = Profile::firstOrNew(['user_id' => $id]);

        return $this->ok('Ad expert profile', [
            'profile' => $p->only(self::DETAILS),
            'level' => $p->level,
            'level_checked' => $p->level_source === 'admin',
            'spend_badge' => ExpertPricing::spendBadge($p->verified_spend_usd),
            'proofs' => Proof::where('user_id', $id)->latest('id')->get()->map(fn (Proof $x) => $this->proofFull($x)),
            'max_proofs' => Proof::MAX_PER_PARTNER,
            'missing' => $this->missing($p),
            'options' => ['platforms' => self::PLATFORMS, 'tracking' => self::TRACKING, 'capabilities' => self::CAPABILITIES,
                'niches' => Profile::NICHES, 'campaign_types' => Profile::CAMPAIGN_TYPES],
        ]);
    }

    /** PUT /marketer/freelance/ad-profile */
    public function save(Request $request): JsonResponse
    {
        $me = $request->user();
        try {
            $data = $request->validate([
                // One word, letters only: a phone number, link or business name does not fit.
                'display_name' => ['required', 'string', 'regex:/^[\p{L}\p{M}\x{200C}\x{200D}]{2,20}$/u'],
                'experience_years' => ['required', 'integer', 'min:0', 'max:40'],
                'platforms' => ['required', 'array', 'min:1'],
                'platforms.*' => ['distinct', Rule::in(self::PLATFORMS)],
                'tracking' => ['present', 'array'],
                'tracking.*' => ['distinct', Rule::in(self::TRACKING)],
                'capabilities' => ['present', 'array'],
                'capabilities.*' => ['distinct', Rule::in(self::CAPABILITIES)],
                'niche' => ['required', Rule::in(Profile::NICHES)],
                'campaign_type' => ['required', Rule::in(Profile::CAMPAIGN_TYPES)],
                'base_dollar_rate' => ['required', 'numeric', 'min:80', 'max:300'],
                'min_daily_budget_usd' => ['required', 'numeric', 'min:1', 'max:10000'],
                'launch_hours_min' => ['required', 'integer', 'min:1', 'max:720'],
                'launch_hours_max' => ['required', 'integer', 'gte:launch_hours_min', 'max:720'],
                'scaling_note' => ['nullable', 'string', 'max:500'],
            ], [
                'display_name.regex' => 'Write only your first name: one word, letters only.',
                'launch_hours_max.gte' => 'The longest launch time can not be less than the shortest.',
            ]);
            if ($me->business_name && mb_strtolower(trim($me->business_name)) === mb_strtolower($data['display_name'])) {
                throw ValidationException::withMessages(['display_name' => ['Use your own first name, not your business name.']]);
            }
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $p = Profile::firstOrNew(['user_id' => $me->id]);
        $p->fill($data);
        $p->skills = array_values(array_unique([...($p->skills ?? []), 'ad_marketer']));
        $priceChanged = $p->exists && $p->freelance_verified_at && $p->getOriginal('base_dollar_rate') !== null
            && $p->isDirty('base_dollar_rate');
        $p->save();
        if ($priceChanged) {
            $this->tellAdmins($me, 'Ad expert changed the price', "now ৳{$this->num($p->base_dollar_rate)} per dollar before markup. Dropshippers already see the new price.");
        }

        return $this->mine($request);
    }

    /** POST /marketer/freelance/proofs (multipart, one screenshot) */
    public function addProof(Request $request): JsonResponse
    {
        $me = $request->user();
        try {
            $data = $request->validate([
                'kind' => ['required', Rule::in(Proof::KINDS)],
                'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
                'account_no' => ['nullable', 'required_if:kind,spend', 'integer', 'min:1', 'max:10'],
                'niche' => ['nullable', Rule::in(Profile::NICHES)],
                'campaign_type' => ['nullable', 'required_if:kind,result', Rule::in(Proof::CAMPAIGN_TYPES)],
                'metrics' => ['nullable', 'array:' . implode(',', Proof::METRICS)],
                'metrics.*' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
                'caption' => ['nullable', 'string', 'max:120'],
            ], ['image.required' => 'Choose a screenshot.', 'account_no.required_if' => 'Choose which ad account this is.',
                'campaign_type.required_if' => 'Choose Purchase or Message.']);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if (Proof::where('user_id', $me->id)->count() >= Proof::MAX_PER_PARTNER) {
            return $this->failed('You can add up to ' . Proof::MAX_PER_PARTNER . ' screenshots. Delete an old one first.', 422);
        }
        $firstWaiting = !Proof::where('user_id', $me->id)->where('status', Proof::PENDING)->exists();
        $proof = Proof::create([
            'user_id' => $me->id, 'kind' => $data['kind'],
            'account_no' => $data['kind'] === 'spend' ? $data['account_no'] : null,
            // The address goes to dropshippers, so it does not carry the expert's id.
            'image' => $request->file('image')->store('marketer-proofs', 'public'),
            'niche' => $data['niche'] ?? null, 'campaign_type' => $data['campaign_type'] ?? null,
            'metrics' => array_map('floatval', array_filter($data['metrics'] ?? [], fn ($v) => $v !== null && $v !== '')) ?: null,
            'caption' => trim((string) ($data['caption'] ?? '')) ?: null, 'status' => Proof::PENDING,
        ]);
        if ($firstWaiting) {
            $this->tellAdmins($me, 'Screenshots to check', 'added new proof screenshots.');
        }

        return $this->ok('Screenshot added. Dropshippers see it after ResellerBrain checks it.', $this->proofFull($proof), 201);
    }

    /** DELETE /marketer/freelance/proofs/{id} */
    public function deleteProof(Request $request, int $id): JsonResponse
    {
        $proof = Proof::where('user_id', $request->user()->id)->find($id);
        if (!$proof) {
            return $this->failed('Screenshot not found.', 404);
        }
        $proof->delete();
        Storage::disk('public')->delete($proof->image);

        return $this->ok('Screenshot deleted');
    }

    /* ======================= Admin ======================= */

    /** GET /admin/freelance/pricing */
    public function pricing(): JsonResponse
    {
        return $this->ok('Prices', ExpertPricing::general());
    }

    /** PUT /admin/freelance/pricing {dollar_markup, service_charge} — for every expert without their own. */
    public function savePricing(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'dollar_markup' => ['required', 'numeric', 'min:0', 'max:100'],
                'service_charge' => ['required', 'numeric', 'min:0', 'max:1000000'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        DB::transaction(function () use ($data, $request) {
            AppSetting::setValue(ExpertPricing::DOLLAR_KEY, (string) round((float) $data['dollar_markup'], 2), $this->adminId($request));
            AppSetting::setValue(ExpertPricing::CHARGE_KEY, (string) round((float) $data['service_charge'], 2), $this->adminId($request));
        });

        return $this->ok('Prices saved', ExpertPricing::general());
    }

    /** GET /admin/freelance/experts/{id} — profile, price with markup, all screenshots and services of one partner. */
    public function adminShow(int $id): JsonResponse
    {
        $user = User::with('marketerProfile')->where('user_type', 'marketer')->find($id);
        if (!$user || !$user->marketerProfile) {
            return $this->failed('Expert not found', 404);
        }
        $p = $user->marketerProfile;

        return $this->ok('Expert', [
            'id' => $user->id, 'name' => $user->name, 'business_name' => $user->business_name, 'banned' => (int) $user->banned,
            'profile' => $p->only([...self::DETAILS, ...self::CHARGE, 'level', 'level_source', 'ad_spend_usd', 'campaigns_run', 'verified_spend_usd', 'dollar_markup', 'skills', 'mask_identity']),
            'verified' => $p->freelance_verified_at !== null,
            'missing' => $this->missing($p),
            'price' => ExpertPricing::full($p),
            'general' => ExpertPricing::general(),
            'proofs' => Proof::where('user_id', $id)->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")->latest('id')->get()->map(fn (Proof $x) => $this->proofFull($x)),
            'services' => MarketerService::where('user_id', $id)->latest('id')
                ->get(['id', 'title', 'short_description', 'cover_image', 'proof_image', 'status', 'images_status', 'images_reject_reason']),
        ]);
    }

    /** PATCH /admin/freelance/experts/{id} {dollar_markup, fee_model, fee_flat, fee_slabs, verified_spend_usd} — null markup or fee_model = the general one. */
    public function adminSave(Request $request, int $id): JsonResponse
    {
        try {
            $data = $request->validate([
                'dollar_markup' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
                'fee_model' => ['sometimes', 'nullable', Rule::in(['flat', 'slab'])],
                'fee_flat' => ['nullable', 'required_if:fee_model,flat', 'numeric', 'min:0', 'max:1000000'],
                'fee_slabs' => ['nullable', 'required_if:fee_model,slab', 'array', 'min:1', 'max:8'],
                'fee_slabs.*.up_to_usd' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
                'fee_slabs.*.fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
                'verified_spend_usd' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000000'],
                'mask_identity' => ['sometimes', 'boolean'],
            ], ['fee_flat.required_if' => 'Write the service charge.', 'fee_slabs.required_if' => 'Add at least one charge step.']);
            $charge = array_key_exists('fee_model', $data) ? [
                'fee_model' => $data['fee_model'],
                'fee_flat' => $data['fee_model'] === 'flat' ? round((float) $data['fee_flat'], 2) : null,
                'fee_slabs' => $data['fee_model'] === 'slab' ? $this->slabs($data['fee_slabs']) : null,
            ] : [];
            $data = $charge + array_diff_key($data, array_flip(self::CHARGE));
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $p = Profile::where('user_id', $id)->first();
        if (!$p) {
            return $this->failed('Expert not found', 404);
        }
        $p->forceFill($data)->save();
        SafeAccessLog::create(['admin_id' => $this->adminId($request), 'user_id' => $id, 'action' => 'price and masking', 'data' => $data]);

        return $this->adminShow($id);
    }

    /** PATCH /admin/freelance/proofs/{id} {status: approved|rejected, reason} */
    public function reviewProof(Request $request, int $id): JsonResponse
    {
        $proof = Proof::find($id);
        if (!$proof) {
            return $this->failed('Screenshot not found', 404);
        }
        try {
            [$status, $reason] = $this->verdict($request);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $proof->update(['status' => $status, 'reject_reason' => $reason, 'reviewed_by' => $this->adminId($request), 'reviewed_at' => now()]);
        if ($reason) {
            $this->tell($proof->user_id, $this->adminId($request), 'Screenshot not accepted', $reason);
        }

        return $this->ok('Saved', $this->proofFull($proof));
    }

    /** PATCH /admin/freelance/services/{id}/images {status: approved|rejected, reason} */
    public function reviewService(Request $request, int $id): JsonResponse
    {
        $service = MarketerService::find($id);
        if (!$service) {
            return $this->failed('Service not found', 404);
        }
        try {
            [$status, $reason] = $this->verdict($request);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $changed = $service->images_status !== $status;
        $service->update(['images_status' => $status, 'images_reject_reason' => $reason]);
        if ($changed) {
            $this->tell($service->user_id, $this->adminId($request), $reason ? 'Service pictures not accepted' : 'Your service is live',
                "\"{$service->title}\"" . ($reason ? ": {$reason}" : ' is now shown to dropshippers.'));
        }

        return $this->ok('Saved', $service->only(['id', 'images_status', 'images_reject_reason']));
    }

    /* ======================= Dropshipper ======================= */

    /** GET /dropshipper/freelance/experts?platform=&niche= */
    public function index(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $profiles = Profile::with('user')->visibleAdExpert()->latest('id')->limit(200)->get()
            ->filter(fn (Profile $p) => ExpertPricing::isSet($p)
                && (!$request->filled('platform') || in_array($request->input('platform'), $p->platforms ?? [], true))
                && (!$request->filled('niche') || $p->niche === $request->input('niche')))->values();
        $ids = $profiles->pluck('user_id')->all();
        $stats = $this->stats($ids);
        $covers = Proof::whereIn('user_id', $ids)->where('status', Proof::APPROVED)->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id');
        $open = $this->openRequests($request->user()->id, $ids);
        $general = ExpertPricing::general();
        $badges = MarketerDocument::badges($ids);

        return $this->ok('Ad experts', ['experts' => $profiles->map(fn (Profile $p) => $this->card($p, $stats[$p->user_id] ?? null, $open[$p->user_id] ?? null, $general, $badges[$p->user_id] ?? [])
            + ['proof_count' => (int) ($covers[$p->user_id] ?? 0)])]);
    }

    /** GET /dropshipper/freelance/experts/{id} — id is the profile id, not the expert's account id. */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $p = Profile::with('user')->visibleAdExpert()->find($id);
        if (!$p || !ExpertPricing::isSet($p)) {
            return $this->failed('This expert is not available now.', 404);
        }
        $text = new ExpertPublicText($p->user);
        $proofs = Proof::where('user_id', $p->user_id)->where('status', Proof::APPROVED)->orderBy('account_no')->latest('id')->get();

        return $this->ok('Ad expert', $this->card($p, $this->stats([$p->user_id])[$p->user_id] ?? null, $this->openRequests($request->user()->id, [$p->user_id])[$p->user_id] ?? null, null, MarketerDocument::badges([$p->user_id])[$p->user_id] ?? []) + [
            'proof_count' => $proofs->count(),
            'scaling_note' => $text->clean($p->scaling_note) ?: null,
            'proofs' => $proofs->map(fn (Proof $x) => ['caption' => $text->clean($x->caption) ?: null]
                + $x->only(['id', 'kind', 'account_no', 'image', 'niche', 'campaign_type', 'metrics'])),
        ]);
    }

    /* ======================= shared ======================= */

    /** What a dropshipper sees of an expert. Only add a field that does not tell how to reach them without ResellerBrain. */
    private function card(Profile $p, ?array $stats, ?array $open, ?array $general = null, array $badges = []): array
    {
        return [
            'id' => $p->id,
            'display_name' => $p->display_name,
            // Only when an admin turned masking off for this expert; phone, email and links stay hidden also then.
            'full_name' => $p->mask_identity === false ? ($p->user->business_name ?: $p->user->name) : null,
            'badges' => $badges, // papers an admin checked: nid, meta, business
            'level' => $p->level_source === 'admin' ? $p->level : null, // only a level an admin set
            'experience_years' => $p->experience_years,
            'platforms' => $p->platforms ?? [],
            'niche' => $p->niche,
            'campaign_type' => $p->campaign_type,
            'tracking' => $p->tracking ?? [],
            'capabilities' => $p->capabilities ?? [],
            'min_daily_budget_usd' => $p->min_daily_budget_usd,
            'launch_hours_min' => $p->launch_hours_min,
            'launch_hours_max' => $p->launch_hours_max,
            'spend_badge' => ExpertPricing::spendBadge($p->verified_spend_usd),
            'price' => ExpertPricing::forDropshipper(ExpertPricing::full($p, $general)),
            'stats' => $stats ?? ['avg_rating' => null, 'reviews' => 0, 'completed' => 0],
            'open_request' => $open,
        ];
    }

    /** What still keeps the expert off the dropshippers' page. */
    private function missing(Profile $p): array
    {
        return array_keys(array_filter([
            'details' => !$p->display_name,
            'price' => !ExpertPricing::isSet($p),
            'listed' => !$p->freelance_listed,
            'verified' => $p->freelance_verified_at === null,
        ]));
    }

    private function proofFull(Proof $x): array
    {
        return $x->only(['id', 'kind', 'account_no', 'image', 'niche', 'campaign_type', 'metrics', 'caption', 'status', 'reject_reason', 'created_at']);
    }

    private function stats(array $userIds): array
    {
        return Hire::whereIn('freelancer_id', $userIds)
            ->selectRaw("freelancer_id, AVG(rating) AS avg_rating, COUNT(rating) AS reviews, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed")
            ->groupBy('freelancer_id')->get()->mapWithKeys(fn ($r) => [(int) $r->freelancer_id => [
                'avg_rating' => $r->avg_rating !== null ? round((float) $r->avg_rating, 1) : null, 'reviews' => (int) $r->reviews, 'completed' => (int) $r->completed,
            ]])->all();
    }

    /** The dropshipper's open request to the expert (not the ones for a single service). */
    private function openRequests(int $dropshipperId, array $userIds): array
    {
        return Hire::where('dropshipper_id', $dropshipperId)->askedFor($userIds)->whereNull('service_id')->where('mode', Hire::MODE_ADMIN)
            ->whereIn('status', Hire::OPEN_STATUSES)->get(['id', 'freelancer_id', 'requested_expert_id', 'status'])
            ->mapWithKeys(fn (Hire $h) => [$h->askedExpertId() => ['id' => $h->id, 'status' => $h->status]])->all();
    }

    /** Steps from low to high ad spend; at most one without an end, and it comes last. */
    private function slabs(array $rows): array
    {
        $rows = array_map(fn ($r) => ['up_to_usd' => isset($r['up_to_usd']) && $r['up_to_usd'] !== '' ? round((float) $r['up_to_usd'], 2) : null,
            'fee' => round((float) $r['fee'], 2)], array_values($rows));
        usort($rows, fn ($a, $b) => ($a['up_to_usd'] ?? INF) <=> ($b['up_to_usd'] ?? INF));
        $limits = array_map(fn ($r) => $r['up_to_usd'] === null ? 'none' : (string) $r['up_to_usd'], $rows);
        if (count($limits) !== count(array_unique($limits))) {
            throw ValidationException::withMessages(['fee_slabs' => ['Two steps have the same ad spend. Change one.']]);
        }

        return $rows;
    }

    /** @return array{0: string, 1: ?string} */
    private function verdict(Request $request): array
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Proof::APPROVED, Proof::REJECTED])],
            'reason' => ['nullable', 'required_if:status,rejected', 'string', 'max:300'],
        ], ['reason.required_if' => 'Write why, so the expert can fix it.']);

        return [$data['status'], $data['status'] === Proof::REJECTED ? trim($data['reason']) : null];
    }

    private function asDropshipper(Request $request): ?JsonResponse
    {
        $u = $request->user();

        return $u?->user_type === 'dropshipper' && (int) $u->banned === 0 ? null : $this->failed('Only an active dropshipper account can hire experts.', 403);
    }

    private function num($n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function tell(int $to, ?int $from, string $title, string $text): void
    {
        $this->notifications->createNotificationSafely(['title' => $title, 'subtitle' => $text, 'created_by' => $from, 'send_to' => $to,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance']);
    }

    private function tellAdmins(User $from, string $title, string $text): void
    {
        if (ActForExpert::admin()) {
            return; // an admin did it
        }
        $this->notifications->createAdminNotifications(['title' => $title, 'subtitle' => ($from->business_name ?: $from->name) . " {$text}", 'created_by' => $from->id,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance']);
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => null], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
