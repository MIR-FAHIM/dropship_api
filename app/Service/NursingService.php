<?php

namespace App\Service;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LoginSuccessLog;
use App\Models\NursingCase;
use App\Models\NursingEvent;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;

/**
 * Nursing funnel (rules agreed with the owner on 2026-12-02):
 *
 *  1. Inactive dropshippers become leads automatically (syncInactiveLeads, daily):
 *       never_started: registered 7+ days ago, no orders
 *       went_quiet:    had orders, none in 30 days, no login in 14 days
 *     Skipped: banned, already an open lead, already in nursing, "not interested" within 60 days.
 *     An order after that closes the lead as "reactivated".
 *  2. Into nursing: admin tags the lead "Take Care" (startCase), or the dropshipper submits the
 *     Take Care form in their panel (submitForm). Both end in one nursing_cases row.
 *  3. Score /10 from the form (age and gender are not scored), band and flags.
 *  4. Stages: setup (tasks from the answers) → review (auto when tasks are done) → initial_working
 *     (admin approves) → first_order (auto: first DELIVERED order) → professional (auto: 5 COMPLETED
 *     orders, the same count as the reliability deposit). paused / dropped by an admin, with a reason.
 */
class NursingService
{
    public const NEVER_STARTED_DAYS = 7;
    public const QUIET_ORDER_DAYS = 30;
    public const QUIET_LOGIN_DAYS = 14;
    public const NOT_INTERESTED_COOLDOWN_DAYS = 60;
    public const PROFESSIONAL_COMPLETED_ORDERS = 5;
    public const STUCK_DAYS = 7;

    /** Delivered (incl. completed / CarryBee paid / partially delivered). */
    public const DELIVERED_STATUSES = [6, 9, 10, 13];

    public const AGE_RANGES = ['18_24', '25_34', '35_44', '45_plus'];
    public const GENDERS = ['male', 'female', 'other', 'prefer_not'];
    public const TIME_OPTIONS = ['lt_1h' => 0.0, '1_2h' => 0.5, '2_4h' => 1.0, 'full_time' => 1.0];

    public const TASK_LABELS = [
        'take_care_form' => 'Fill in the Take Care form',
        'create_facebook_page' => 'Create your Facebook page and submit its link',
        'submit_page_links' => 'Submit your Facebook page link(s)',
        'submit_ecommerce_link' => 'Submit your e-commerce site link',
        'install_whatsapp_business' => 'Install WhatsApp Business',
    ];

    public function __construct(private readonly OrderAccountingService $accounting)
    {
    }

    /* ======================================================================
     * 1. Inactive dropshippers → leads
     * ==================================================================== */

    /**
     * @return array{created: int, reopened: int, reactivated: int, skipped: int}
     */
    public function syncInactiveLeads(?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : now();
        $stats = ['created' => 0, 'reopened' => 0, 'reactivated' => 0, 'skipped' => 0];

        // a) Close auto leads whose dropshipper ordered again.
        Lead::whereNotNull('inactive_reason')
            ->whereIn('status', ['new', 'contacted'])
            ->whereNotNull('user_id')
            ->get()
            ->each(function (Lead $lead) use (&$stats) {
                $since = $lead->inactive_detected_at ?? $lead->created_at;
                if (Order::where('user_id', $lead->user_id)->where('created_at', '>=', $since)->exists()) {
                    $lead->update(['status' => 'reactivated']);
                    $this->leadLog($lead, 'status', $lead->getOriginal('status'), 'reactivated', 'Placed an order again: closed automatically.');
                    $stats['reactivated']++;
                }
            });

        // b) Find inactive dropshippers.
        $users = User::query()
            ->where('user_type', 'dropshipper')
            ->where('banned', 0)
            ->select(['id', 'name', 'phone', 'created_at'])
            ->withCount('orders')
            ->withMax('orders', 'created_at')
            ->get();

        $lastLogins = LoginSuccessLog::whereIn('user_id', $users->pluck('id'))
            ->selectRaw('user_id, MAX(created_at) as last_login')
            ->groupBy('user_id')
            ->pluck('last_login', 'user_id');
        $inNursing = NursingCase::where('stage', '!=', NursingCase::STAGE_DROPPED)->pluck('user_id')->flip();

        foreach ($users as $user) {
            $reason = $this->inactiveReason($user, $lastLogins[$user->id] ?? null, $now);
            if (!$reason || $inNursing->has($user->id)) {
                continue;
            }
            $result = $this->upsertInactiveLead($user, $reason, $now);
            $stats[$result]++;
        }

        return $stats;
    }

    public function inactiveReason(User $user, $lastLogin, Carbon $now): ?string
    {
        $orders = (int) ($user->orders_count ?? Order::where('user_id', $user->id)->count());
        if ($orders === 0) {
            return $user->created_at && $user->created_at->lte($now->copy()->subDays(self::NEVER_STARTED_DAYS)) ? 'never_started' : null;
        }

        $lastOrder = $user->orders_max_created_at ?? Order::where('user_id', $user->id)->max('created_at');
        $quietOrders = $lastOrder && Carbon::parse($lastOrder)->lte($now->copy()->subDays(self::QUIET_ORDER_DAYS));
        $quietLogin = !$lastLogin || Carbon::parse($lastLogin)->lte($now->copy()->subDays(self::QUIET_LOGIN_DAYS));

        return $quietOrders && $quietLogin ? 'went_quiet' : null;
    }

    /** @return string created | reopened | skipped */
    private function upsertInactiveLead(User $user, string $reason, Carbon $now): string
    {
        $normalized = Lead::normalizePhone($user->phone);
        $lead = Lead::where('user_id', $user->id)->latest('id')->first()
            ?? ($normalized !== '' ? Lead::where('phone_normalized', $normalized)->whereNull('user_id')->latest('id')->first() : null);

        if ($lead) {
            if (in_array($lead->status, ['new', 'contacted'], true)) {
                if (!$lead->inactive_reason) {
                    $lead->update(['inactive_reason' => $reason, 'inactive_detected_at' => $now, 'user_id' => $user->id]);
                }

                return 'skipped';
            }
            $saidNo = $lead->status === 'cancelled' || $lead->followup_tag === 'not_interested';
            if ($saidNo && $lead->updated_at && $lead->updated_at->gt($now->copy()->subDays(self::NOT_INTERESTED_COOLDOWN_DAYS))) {
                return 'skipped';
            }

            $from = $lead->status;
            $lead->update([
                'status' => 'new',
                'followup_tag' => null,
                'user_id' => $user->id,
                'inactive_reason' => $reason,
                'inactive_detected_at' => $now,
            ]);
            $this->leadLog($lead, 'status', $from, 'new', 'Inactive again (' . str_replace('_', ' ', $reason) . '): reopened automatically.');

            return 'reopened';
        }

        if ($normalized === '') {
            return 'skipped'; // no phone: nobody can call them
        }

        $lead = Lead::create([
            'name' => $user->name ?: 'Dropshipper #' . $user->id,
            'phone' => $user->phone,
            'phone_normalized' => $normalized,
            'role' => 'dropshipper',
            'status' => 'new',
            'source' => 'auto_inactive',
            'user_id' => $user->id,
            'inactive_reason' => $reason,
            'inactive_detected_at' => $now,
            'note' => $reason === 'never_started'
                ? 'Registered but never placed an order.'
                : 'Ordered before, but no order in ' . self::QUIET_ORDER_DAYS . ' days and no login in ' . self::QUIET_LOGIN_DAYS . ' days.',
        ]);
        $this->leadLog($lead, 'created', null, 'new', 'Added automatically: ' . str_replace('_', ' ', $reason) . '.');

        return 'created';
    }

    private function leadLog(Lead $lead, string $type, ?string $from, ?string $to, ?string $note, ?int $adminId = null): void
    {
        LeadActivity::create([
            'lead_id' => $lead->id,
            'admin_id' => $adminId,
            'type' => $type,
            'from_value' => $from,
            'to_value' => $to,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /* ======================================================================
     * 2. Into nursing
     * ==================================================================== */

    /** Admin tags a lead "Take Care". */
    public function takeCareFromLead(Lead $lead, int $adminId, ?string $note = null): NursingCase
    {
        $user = $lead->user_id ? User::find($lead->user_id) : null;
        if (!$user && $lead->phone_normalized) {
            $user = User::where('user_type', 'dropshipper')->get(['id', 'phone'])
                ->first(fn (User $u) => Lead::normalizePhone($u->phone) === $lead->phone_normalized);
        }
        if (!$user || $user->user_type !== 'dropshipper') {
            throw ValidationException::withMessages(['lead' => 'This lead has no ResellerBrain dropshipper account, so they can\'t enter nursing yet. Ask them to register first.']);
        }

        return DB::transaction(function () use ($lead, $user, $adminId, $note) {
            $case = $this->startCase($user, 'admin_tag', $adminId, $lead);
            $from = $lead->status;
            $lead->update(['user_id' => $user->id, 'status' => 'converted', 'converted_at' => now(), 'followup_tag' => 'interested']);
            $this->leadLog($lead, 'status', $from, 'converted', trim('Take Care: moved to nursing. ' . ($note ?? '')), $adminId);
            if ($note) {
                $this->event($case, $adminId, 'note', null, null, $note);
            }

            return $case;
        });
    }

    /** Creates the case if the dropshipper isn't in nursing yet (a dropped case is restarted). */
    public function startCase(User $user, string $via, ?int $actorId = null, ?Lead $lead = null): NursingCase
    {
        $case = NursingCase::where('user_id', $user->id)->first();
        if ($case && $case->stage !== NursingCase::STAGE_DROPPED) {
            if ($lead && !$case->lead_id) {
                $case->update(['lead_id' => $lead->id]);
            }

            return $case;
        }

        $lead ??= Lead::where('user_id', $user->id)->latest('id')->first();
        $tasks = ['take_care_form' => ['required' => true, 'done_at' => null]];

        if ($case) {
            $from = $case->stage;
            $case->update([
                'stage' => NursingCase::STAGE_SETUP, 'previous_stage' => $from, 'entered_via' => $via, 'lead_id' => $lead?->id ?? $case->lead_id,
                'stage_changed_at' => now(), 'stage_note' => null,
            ]);
            $this->event($case, $actorId, 'started', $from, NursingCase::STAGE_SETUP, 'Restarted nursing.');
        } else {
            $case = NursingCase::create([
                'user_id' => $user->id,
                'lead_id' => $lead?->id,
                'stage' => NursingCase::STAGE_SETUP,
                'entered_via' => $via,
                'tasks' => $tasks,
                'stage_changed_at' => now(),
            ]);
            $this->event($case, $actorId, 'started', null, NursingCase::STAGE_SETUP, $via === 'admin_tag' ? 'Tagged "Take Care" by admin.' : 'Joined by filling in the Take Care form.');
        }

        if ($via === 'admin_tag') {
            app(NotificationService::class)->createNotificationSafely([
                'title' => 'Take Care: we will help you grow',
                'subtitle' => 'Open Take Care from your dashboard and fill in the short form, so our team can guide you to your first sale.',
                'created_by' => $actorId,
                'send_to' => $user->id,
                'is_seen' => false,
                'type' => 'nursing',
                'is_active' => true,
                'module' => 'nursing',
            ]);
        }

        // They may already have delivered orders.
        $this->syncProgress($case->fresh());

        return $case->fresh();
    }

    /* ======================================================================
     * 3. Take Care form + score
     * ==================================================================== */

    public function validateAnswers(array $input): array
    {
        /** @var ValidatorContract $v */
        $v = Validator::make($input, [
            'has_facebook_page' => ['required', 'boolean'],
            'facebook_page_count' => ['required_if:has_facebook_page,true,1', 'nullable', 'integer', 'min:1', 'max:100'],
            'facebook_page_links' => ['nullable', 'array', 'max:20'],
            'facebook_page_links.*' => ['string', 'max:500'],
            'whatsapp_business' => ['required', 'boolean'],
            'instagram' => ['required', 'boolean'],
            'linkedin' => ['required', 'boolean'],
            'understands_dropshipping' => ['required', 'boolean'],
            'sold_on_facebook' => ['required', 'boolean'],
            'has_ecommerce' => ['required', 'boolean'],
            'ecommerce_link' => ['nullable', 'string', 'max:500'],
            'sales_experience' => ['required', 'boolean'],
            'uses_ai' => ['required', 'boolean'],
            'can_talk_to_customers' => ['required', 'boolean'],
            'tried_reseller_platform' => ['required', 'boolean'],
            'age_range' => ['required', 'in:' . implode(',', self::AGE_RANGES)],
            'gender' => ['nullable', 'in:' . implode(',', self::GENDERS)],
            'sales_rating' => ['required', 'integer', 'min:1', 'max:5'],
            'time_available' => ['required', 'in:' . implode(',', array_keys(self::TIME_OPTIONS))],
            'interest_categories' => ['nullable', 'string', 'max:500'],
            'best_call_time' => ['nullable', 'string', 'max:100'],
        ], [
            'required' => 'Please answer every question.',
            'facebook_page_count.required_if' => 'How many Facebook pages do you have?',
        ]);
        $data = $v->validate();

        foreach (['has_facebook_page', 'whatsapp_business', 'instagram', 'linkedin', 'understands_dropshipping', 'sold_on_facebook',
            'has_ecommerce', 'sales_experience', 'uses_ai', 'can_talk_to_customers', 'tried_reseller_platform'] as $bool) {
            $data[$bool] = filter_var($data[$bool], FILTER_VALIDATE_BOOLEAN);
        }
        $data['facebook_page_links'] = $this->cleanLinks($data['facebook_page_links'] ?? []);
        $data['ecommerce_link'] = $this->cleanLink($data['ecommerce_link'] ?? null);
        if (!$data['has_facebook_page']) {
            $data['facebook_page_count'] = 0;
        }

        return $data;
    }

    /** Score /10 — age and gender are not scored. */
    public static function score(array $a): array
    {
        $score = 0.0;
        $score += !empty($a['can_talk_to_customers']) ? 1.5 : 0;
        if (!empty($a['has_facebook_page'])) {
            $score += 1.0 + ((int) ($a['facebook_page_count'] ?? 0) >= 2 ? 0.5 : 0);
        }
        $score += !empty($a['sold_on_facebook']) ? 1.0 : 0;
        $score += !empty($a['sales_experience']) ? 1.0 : 0;
        $score += !empty($a['understands_dropshipping']) ? 1.0 : 0;
        $score += self::TIME_OPTIONS[$a['time_available'] ?? 'lt_1h'] ?? 0;
        $rating = max(1, min(5, (int) ($a['sales_rating'] ?? 1)));
        $score += ($rating - 1) / 4;
        $score += !empty($a['whatsapp_business']) ? 0.5 : 0;
        $score += !empty($a['uses_ai']) ? 0.5 : 0;
        $score += !empty($a['has_ecommerce']) ? 0.5 : 0;
        $score += !empty($a['tried_reseller_platform']) ? 0.5 : 0;
        $score += !empty($a['instagram']) ? 0.25 : 0;
        $score += !empty($a['linkedin']) ? 0.25 : 0;
        $score = round(min(10, $score), 1);

        $flags = [];
        if (empty($a['can_talk_to_customers'])) {
            $flags[] = 'cannot_talk_to_customers';
        }
        if (($a['time_available'] ?? null) === 'lt_1h') {
            $flags[] = 'little_time';
        }

        return [
            'score' => $score,
            'band' => $score < 4 ? 'beginner' : ($score < 7 ? 'growing' : 'ready'),
            'flags' => $flags,
        ];
    }

    /** Dropshipper (or an admin on their behalf) submits the Take Care form. */
    public function submitForm(User $user, array $input, ?int $actorId = null): NursingCase
    {
        $answers = $this->validateAnswers($input);
        $wasSubmitted = (bool) NursingCase::where('user_id', $user->id)->whereNotNull('form_submitted_at')->value('id');

        $case = DB::transaction(function () use ($user, $answers, $actorId) {
            $case = NursingCase::where('user_id', $user->id)->first();
            if (!$case || $case->stage === NursingCase::STAGE_DROPPED) {
                $case = $this->startCase($user, 'self_form', $actorId ?? $user->id);
                $lead = Lead::where('user_id', $user->id)->whereIn('status', ['new', 'contacted'])->latest('id')->first();
                if ($lead) {
                    $lead->update(['status' => 'converted', 'converted_at' => now(), 'followup_tag' => 'interested']);
                    $this->leadLog($lead, 'status', 'new', 'converted', 'Filled in the Take Care form: moved to nursing.');
                    $case->update(['lead_id' => $case->lead_id ?? $lead->id]);
                }
            }

            $scored = self::score($answers);
            $links = $answers['facebook_page_links'] ?: ($case->facebook_page_links ?? []);
            $site = $answers['ecommerce_link'] ?: $case->ecommerce_link;
            unset($answers['facebook_page_links'], $answers['ecommerce_link']);

            $case->update([
                'answers' => $answers,
                'form_submitted_at' => now(),
                'score' => $scored['score'],
                'score_band' => $scored['band'],
                'flags' => $scored['flags'],
                'facebook_page_links' => $links,
                'ecommerce_link' => $site,
                'tasks' => $this->buildTasks($answers, $case->tasks ?? [], $links, $site),
            ]);
            $this->event($case, $actorId ?? $user->id, 'form', null, null,
                "Take Care form submitted. Score {$scored['score']}/10 ({$scored['band']})" . ($actorId && $actorId !== $user->id ? ' — filled in by admin.' : '.'));

            $this->advanceFromSetupIfReady($case->fresh());

            return $case->fresh();
        });

        // Tell the admins (in-app + push) when the dropshipper fills it in themselves.
        if (!$actorId || $actorId === $user->id) {
            $this->alertAdminsFormSubmitted($user, $case, $wasSubmitted);
        }

        return $case;
    }

    private function alertAdminsFormSubmitted(User $user, NursingCase $case, bool $updated): void
    {
        try {
            $bands = ['beginner' => '🌱 Beginner', 'growing' => '🌿 Growing', 'ready' => '🌳 Ready'];
            $flags = collect($case->flags ?? [])->map(fn ($f) => ['cannot_talk_to_customers' => "can't talk to customers", 'little_time' => 'less than 1h a day'][$f] ?? $f);
            $who = $user->name ?: 'A dropshipper';
            $subtitle = "{$who} ({$user->phone}) " . ($updated ? 'updated' : 'filled in') . " the Take Care form. "
                . "Score {$case->score}/10 · " . ($bands[$case->score_band] ?? $case->score_band)
                . ($flags->isNotEmpty() ? ' · ⚠ ' . $flags->implode(', ') : '') . '.';

            app(AdminAlertService::class)->send(
                $updated ? 'Take Care form updated' : 'New Take Care form',
                $subtitle,
                [
                    'type' => 'nursing_form',
                    'nursing_case_id' => (string) $case->id,
                    'user_id' => (string) $user->id,
                    'score' => (string) $case->score,
                    'url' => '/admin-panel/nursing',
                ],
                $user->id,
                'nursing',
                'nursing'
            );
        } catch (\Throwable $e) {
            Log::warning('Take Care admin alert failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** Tasks that follow from the answers; keeps "done" dates of tasks already done. */
    private function buildTasks(array $answers, array $old, array $links, ?string $site): array
    {
        $done = fn (string $key, bool $isDone) => $isDone ? ($old[$key]['done_at'] ?? now()->toIso8601String()) : null;
        $tasks = ['take_care_form' => ['required' => true, 'done_at' => $done('take_care_form', true)]];
        if ($answers['has_facebook_page']) {
            $tasks['submit_page_links'] = ['required' => true, 'done_at' => $done('submit_page_links', count($links) > 0)];
        } else {
            $tasks['create_facebook_page'] = ['required' => true, 'done_at' => $done('create_facebook_page', count($links) > 0)];
        }
        if ($answers['has_ecommerce']) {
            $tasks['submit_ecommerce_link'] = ['required' => true, 'done_at' => $done('submit_ecommerce_link', (bool) $site)];
        }
        if (!$answers['whatsapp_business']) {
            $tasks['install_whatsapp_business'] = ['required' => true, 'done_at' => $old['install_whatsapp_business']['done_at'] ?? null];
        }

        return $tasks;
    }

    /** Dropshipper sends page links / site link / "WhatsApp Business installed". */
    public function updateTasks(User $user, array $input): NursingCase
    {
        $case = NursingCase::where('user_id', $user->id)->first();
        if (!$case) {
            throw ValidationException::withMessages(['case' => 'Fill in the Take Care form first.']);
        }
        $data = Validator::make($input, [
            'facebook_page_links' => ['nullable', 'array', 'max:20'],
            'facebook_page_links.*' => ['string', 'max:500'],
            'ecommerce_link' => ['nullable', 'string', 'max:500'],
            'whatsapp_business_done' => ['nullable', 'boolean'],
        ])->validate();

        $links = array_key_exists('facebook_page_links', $data) ? $this->cleanLinks($data['facebook_page_links'] ?? []) : ($case->facebook_page_links ?? []);
        if (array_key_exists('facebook_page_links', $data) && ($data['facebook_page_links'] ?? []) && !$links) {
            throw ValidationException::withMessages(['facebook_page_links' => 'Enter a valid Facebook page link, e.g. facebook.com/yourpage.']);
        }
        $site = array_key_exists('ecommerce_link', $data) ? $this->cleanLink($data['ecommerce_link']) : $case->ecommerce_link;
        if (array_key_exists('ecommerce_link', $data) && trim((string) $data['ecommerce_link']) !== '' && !$site) {
            throw ValidationException::withMessages(['ecommerce_link' => 'Enter a valid website link, e.g. myshop.com.']);
        }

        $tasks = $case->tasks ?? [];
        $stamp = now()->toIso8601String();
        foreach (['create_facebook_page', 'submit_page_links'] as $key) {
            if (isset($tasks[$key])) {
                $tasks[$key]['done_at'] = $links ? ($tasks[$key]['done_at'] ?? $stamp) : null;
            }
        }
        if (isset($tasks['submit_ecommerce_link'])) {
            $tasks['submit_ecommerce_link']['done_at'] = $site ? ($tasks['submit_ecommerce_link']['done_at'] ?? $stamp) : null;
        }
        if (isset($tasks['install_whatsapp_business']) && array_key_exists('whatsapp_business_done', $data)) {
            $tasks['install_whatsapp_business']['done_at'] = filter_var($data['whatsapp_business_done'], FILTER_VALIDATE_BOOLEAN)
                ? ($tasks['install_whatsapp_business']['done_at'] ?? $stamp) : null;
        }

        $case->update(['facebook_page_links' => $links, 'ecommerce_link' => $site, 'tasks' => $tasks]);
        $this->event($case, $user->id, 'tasks', null, null, 'Updated their setup: ' . count($links) . ' page link(s)' . ($site ? ', site link' : '') . '.');
        $this->advanceFromSetupIfReady($case->fresh());

        return $case->fresh();
    }

    public static function tasksDone(NursingCase $case): bool
    {
        $tasks = $case->tasks ?? [];
        if (!$tasks || empty($tasks['take_care_form']['done_at'])) {
            return false;
        }
        foreach ($tasks as $task) {
            if (!empty($task['required']) && empty($task['done_at'])) {
                return false;
            }
        }

        return true;
    }

    private function advanceFromSetupIfReady(NursingCase $case): void
    {
        if ($case->stage === NursingCase::STAGE_SETUP && self::tasksDone($case)) {
            $this->moveStage($case, NursingCase::STAGE_REVIEW, null, 'Setup tasks done: waiting for admin review.');
        }
    }

    private function cleanLinks(array $links): array
    {
        return collect($links)->map(fn ($l) => $this->cleanLink($l))->filter()->unique()->values()->all();
    }

    private function cleanLink(?string $link): ?string
    {
        $link = trim((string) $link);
        if ($link === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $link)) {
            $link = 'https://' . $link;
        }

        return filter_var($link, FILTER_VALIDATE_URL) && str_contains(parse_url($link, PHP_URL_HOST) ?? '', '.') ? $link : null;
    }

    /* ======================================================================
     * 4. Stages
     * ==================================================================== */

    /** Admin moves (first_order / professional are automatic only). */
    public function adminMove(NursingCase $case, string $to, int $adminId, ?string $note = null): NursingCase
    {
        $allowed = [NursingCase::STAGE_SETUP, NursingCase::STAGE_REVIEW, NursingCase::STAGE_INITIAL, NursingCase::STAGE_PAUSED, NursingCase::STAGE_DROPPED];
        if (!in_array($to, $allowed, true)) {
            throw ValidationException::withMessages(['stage' => 'First order and Professional are set automatically from delivered / completed orders.']);
        }
        if ($to === $case->stage) {
            throw ValidationException::withMessages(['stage' => 'Already in this stage.']);
        }
        $goingBack = array_search($to, NursingCase::FUNNEL, true) < array_search($case->stage, NursingCase::FUNNEL, true);
        if ((in_array($to, [NursingCase::STAGE_PAUSED, NursingCase::STAGE_DROPPED], true) || ($goingBack && in_array($case->stage, NursingCase::FUNNEL, true)))
            && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Write a reason.']);
        }
        if ($to === NursingCase::STAGE_INITIAL && !in_array($case->stage, [NursingCase::STAGE_REVIEW, NursingCase::STAGE_PAUSED, NursingCase::STAGE_SETUP], true)) {
            throw ValidationException::withMessages(['stage' => 'Only a reviewed case can start initial working.']);
        }

        $this->moveStage($case, $to, $adminId, $note);
        $this->syncProgress($case->fresh()); // a resumed case may already have delivered orders

        return $case->fresh();
    }

    public function moveStage(NursingCase $case, string $to, ?int $actorId, ?string $note = null): void
    {
        $from = $case->stage;
        $updates = ['stage' => $to, 'previous_stage' => $from, 'stage_changed_at' => now(), 'stage_note' => $note];
        if ($to === NursingCase::STAGE_FIRST_ORDER && !$case->first_order_at) {
            $updates['first_order_at'] = now();
        }
        if ($to === NursingCase::STAGE_PROFESSIONAL && !$case->professional_at) {
            $updates['professional_at'] = now();
            $updates['first_order_at'] = $case->first_order_at ?? now();
        }
        $case->update($updates);
        $this->event($case, $actorId, $actorId ? 'stage' : 'auto', $from, $to, $note);
    }

    /** Automatic moves from the dropshipper's real orders. */
    public function syncProgress(NursingCase $case): void
    {
        if (in_array($case->stage, [NursingCase::STAGE_DROPPED, NursingCase::STAGE_PROFESSIONAL], true)) {
            return;
        }
        $completed = (int) $this->accounting->checkAdvanceEligibility($case->user_id)['completed_orders_count'];
        if ($completed >= self::PROFESSIONAL_COMPLETED_ORDERS) {
            $this->moveStage($case, NursingCase::STAGE_PROFESSIONAL, null, "{$completed} completed orders: professional dropshipper.");

            return;
        }
        if ($case->stage !== NursingCase::STAGE_FIRST_ORDER
            && Order::where('user_id', $case->user_id)->whereIn('status', self::DELIVERED_STATUSES)->exists()) {
            $this->moveStage($case, NursingCase::STAGE_FIRST_ORDER, null, 'First order delivered.');
        }
    }

    /** Order status changed: move the dropshipper's case if needed (never breaks the order update). */
    public static function onOrderStatusChanged(Order $order): void
    {
        try {
            $case = NursingCase::where('user_id', $order->user_id)->first();
            if ($case) {
                app(self::class)->syncProgress($case);
            }
        } catch (\Throwable $e) {
            Log::warning('Nursing progress sync failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    public function event(NursingCase $case, ?int $actorId, string $type, ?string $from = null, ?string $to = null, ?string $note = null): void
    {
        NursingEvent::create([
            'nursing_case_id' => $case->id,
            'actor_id' => $actorId,
            'type' => $type,
            'from_stage' => $from,
            'to_stage' => $to,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /* ======================================================================
     * 5. Report
     * ==================================================================== */

    public function funnel(Carbon $from, Carbon $to): array
    {
        $current = NursingCase::selectRaw('stage, COUNT(*) as c')->groupBy('stage')->pluck('c', 'stage');
        $started = NursingCase::whereBetween('created_at', [$from, $to]);
        $firstOrderDays = NursingCase::whereNotNull('first_order_at')->whereBetween('first_order_at', [$from, $to])
            ->get(['created_at', 'first_order_at'])
            ->map(fn ($c) => $c->created_at->diffInHours($c->first_order_at) / 24);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'inactive_leads' => [
                'created' => Lead::where('source', 'auto_inactive')->whereBetween('created_at', [$from, $to])->count(),
                'never_started_open' => Lead::where('inactive_reason', 'never_started')->whereIn('status', ['new', 'contacted'])->count(),
                'went_quiet_open' => Lead::where('inactive_reason', 'went_quiet')->whereIn('status', ['new', 'contacted'])->count(),
                'reactivated' => Lead::where('status', 'reactivated')->whereBetween('updated_at', [$from, $to])->count(),
            ],
            'entered_nursing' => (clone $started)->count(),
            'entered_by_admin_tag' => (clone $started)->where('entered_via', 'admin_tag')->count(),
            'entered_by_form' => (clone $started)->where('entered_via', 'self_form')->count(),
            'reached_first_order' => NursingCase::whereBetween('first_order_at', [$from, $to])->count(),
            'reached_professional' => NursingCase::whereBetween('professional_at', [$from, $to])->count(),
            'avg_days_to_first_order' => $firstOrderDays->isNotEmpty() ? round($firstOrderDays->avg(), 1) : null,
            'by_stage' => collect(NursingCase::STAGES)->mapWithKeys(fn ($s) => [$s => (int) ($current[$s] ?? 0)])->all(),
            'link' => $this->linkFunnel($from, $to),
        ];
    }

    /**
     * People who opened the Take Care link in the period, and how far those same people got
     * (within 7 days of the end of the period). One browser counts once.
     */
    public function linkFunnel(Carbon $from, Carbon $to): array
    {
        $visitors = [];
        ActivityLog::query()
            ->where('action', ActivityLog::TAKE_CARE_LINK)
            ->whereBetween('created_at', [$from, $to->copy()->addDays(7)])
            ->orderBy('id')
            ->select(['id', 'subject', 'meta', 'created_at'])
            ->lazyById(1000)
            ->each(function (ActivityLog $row) use (&$visitors, $to) {
                $id = $row->meta['visitor'] ?? null;
                if (!$id) {
                    return;
                }
                if ($row->subject === 'opened' && !isset($visitors[$id]) && $row->created_at->lte($to)) {
                    // Before channels were tracked, the link was only sent on WhatsApp.
                    $visitors[$id] = ['guest' => (bool) ($row->meta['guest'] ?? false), 'channel' => $row->meta['channel'] ?? 'whatsapp', 'steps' => []];
                }
                if (isset($visitors[$id])) {
                    $visitors[$id]['steps'][$row->subject] = true;
                }
            });

        $all = collect($visitors);
        $reached = fn ($set, array $steps) => $set->filter(fn ($v) => array_intersect($steps, array_keys($v['steps'])) !== [])->count();
        // A later step proves the earlier ones, even if that one message was lost.
        $inside = ['logged_in', 'form_started', 'submitted', 'already_submitted'];
        $count = fn ($set) => [
            'opened' => $set->count(),
            'opened_logged_out' => $set->where('guest', true)->count(),
            'logged_in' => $reached($set, $inside),
            'logged_in_after_login_page' => $reached($set->where('guest', true), $inside),
            'already_submitted' => $reached($set, ['already_submitted']),
            'form_started' => $reached($set, ['form_started', 'submitted']),
            'submitted' => $reached($set, ['submitted']),
        ];

        return $count($all) + ['by_channel' => $all->groupBy('channel')
            ->map(fn ($set, $channel) => ['channel' => $channel] + $count($set))->sortByDesc('opened')->values()->all()];
    }
}
