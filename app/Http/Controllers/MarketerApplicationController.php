<?php

namespace App\Http\Controllers;

use App\Models\MarketerDocument;
use App\Models\MarketerProfile as Profile;
use App\Models\User;
use App\Service\MarketerCommissionService;
use App\Service\NotificationService;
use App\Service\PrivateFiles;
use App\Service\RegistrationErrorLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Partner Portal F8 — partner sign-up, approval, level and profile.
 * Apply (public) → account is created blocked with status "pending" → an admin approves
 * (account opens) or rejects. Level: Pro if ad spend ≥ $10k or campaigns ≥ 100, else Mid;
 * the admin can override it. The level sets the commission rate (Pro 20%, Mid 15%) unless
 * the admin gave the marketer a custom rate.
 */
class MarketerApplicationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly MarketerCommissionService $commissions,
    ) {
    }

    /* ======================= Public ======================= */

    /** POST /partner/apply (multipart, no login) */
    public function apply(Request $request): JsonResponse
    {
        $request->merge(['email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : $request->input('email')]);
        $this->normalizeLinks($request);
        try {
            $data = $request->validate($this->detailRules(creating: true), $this->detailMessages());
        } catch (ValidationException $e) {
            RegistrationErrorLogger::log($request, 'Partner registration: form not accepted', null, 'warning', $e);

            return $this->fail(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        }
        if ($error = $this->whatsappError($data['whatsapp'])) {
            RegistrationErrorLogger::log($request, "Partner registration: WhatsApp number not accepted | {$error}", null, 'warning');

            return $this->fail($error, ['whatsapp' => [$error]], 422);
        }

        $stored = $private = [];
        try {
            $user = $this->createApplicant($request, $data, $stored, $private);
        } catch (\Throwable $e) {
            // Nothing was saved (the transaction rolled back); remove images it had already stored.
            foreach ($stored as $path) {
                Storage::disk('public')->delete($path);
            }
            foreach ($private as $path) {
                PrivateFiles::delete($path);
            }

            return $this->applyFailed($request, $e);
        }

        // Admin → Settings → Auto approval: the partner can sign in right away, or waits for review.
        $approved = app(\App\Service\AutoApprovalService::class)->handleNewAccount($user);
        $user->refresh()->load('marketerProfile');

        try {
            $level = $user->marketerProfile->level === Profile::LEVEL_PRO ? 'Upper Level (Pro)' : 'Mid Level';
            $this->notifications->createAdminNotifications([
                'title' => $approved ? 'New partner (approved automatically)' : 'New partner application',
                'subtitle' => ($user->business_name ?: $user->name) . " applied as a marketing partner ({$level})."
                    . ($approved ? ' Approved automatically by your Auto approval setting.' : ' Review it in Marketers.'),
                'created_by' => $user->id, 'is_seen' => false, 'type' => 'partner_application', 'is_active' => true, 'image' => null, 'module' => 'marketer',
            ]);
        } catch (\Throwable $e) {
            // The account is created; only the admin alert failed. Log it, don't fail the applicant.
            RegistrationErrorLogger::log($request, 'Partner registration: account created but the admin notification failed', $user, 'warning', $e);
        }

        return $this->ok($approved
            ? 'Your partner account is ready. You can sign in now.'
            : 'Application received. We will email you when it is approved.', [
            'name' => $user->name, 'email' => $user->email,
            'level' => $user->marketerProfile->level,
            'application_status' => $user->marketerProfile->application_status,
            'approved' => $approved,
        ], 201);
    }

    /** Creates the blocked marketer account + pending profile in one transaction. */
    private function createApplicant(Request $request, array $data, array &$stored, array &$private): User
    {
        return DB::transaction(function () use ($request, $data, &$stored, &$private) {
            $user = User::create([
                'name' => trim($data['name']),
                'business_name' => $data['business_name'] ?? null,
                'email' => $data['email'],
                'phone' => $this->normalizeMobile($data['whatsapp']),
                'password' => Hash::make($data['password']),
                'user_type' => 'marketer',
                'role' => 'marketer',
                'banned' => 1, // can't sign in until an admin approves
            ]);
            $profile = new Profile(['user_id' => $user->id, 'application_status' => Profile::STATUS_PENDING, 'level_source' => 'auto']);
            $this->fillDetails($profile, $request, $data, $user->id);
            foreach (['avatar', 'agency_logo', 'campaign_screenshot'] as $col) {
                if ($request->hasFile($col) && $profile->{$col}) {
                    $stored[] = $profile->{$col};
                }
            }
            $profile->save();
            foreach (MarketerDocument::REQUIRED as $type) { // the NID goes to the private disk, never to a public address
                $private[] = $path = PrivateFiles::store($request->file($type), "marketer-documents/{$user->id}");
                MarketerDocument::create(['user_id' => $user->id, 'type' => $type, 'file' => $path, 'mime' => $request->file($type)->getMimeType()]);
            }

            return $user;
        });
    }

    /**
     * Logs the failure to the admin Registration error log and tells the applicant what went
     * wrong in plain words, with a reference code (the log id) they can quote to support.
     * Raw database or server messages are never shown to the public.
     */
    private function applyFailed(Request $request, \Throwable $e): JsonResponse
    {
        $logId = RegistrationErrorLogger::log($request, 'Partner registration: could not create the account', null, 'error', $e);
        $reference = $logId ? "ERR-{$logId}" : null;
        $text = strtolower($e->getMessage());
        $reply = fn (string $message, ?array $errors, int $status) => response()->json([
            'status' => 'failed', 'message' => $message, 'errors' => $errors, 'reference' => $reference,
        ], $status);

        // Same email or WhatsApp registered at the same moment (unique key).
        if ($e instanceof \Illuminate\Database\QueryException && (str_contains($text, 'duplicate') || str_contains($text, 'unique'))) {
            $field = str_contains($text, 'phone') ? 'whatsapp' : 'email';
            $msg = $field === 'whatsapp'
                ? 'This WhatsApp number is already registered. Sign in, or use another number.'
                : 'This email is already registered. Sign in, or use another email.';

            return $reply($msg, [$field => [$msg]], 422);
        }

        // The images could not be saved on the server.
        if ($e instanceof \League\Flysystem\FilesystemException || str_contains($text, 'unable to write') || str_contains($text, 'failed to open stream')) {
            return $reply('We could not save your images. Try smaller JPG or PNG files (up to 5 MB each), or send the form without images.'
                . ($reference ? " Reference: {$reference}" : ''), null, 500);
        }

        return $reply('Your application could not be saved because of a problem on our side. Please try again in a few minutes.'
            . ($reference ? " If it keeps happening, contact support with this code: {$reference}" : ''), null, 500);
    }

    /* ======================= Admin ======================= */

    /** POST /admin/marketers/{id}/approve */
    public function approve(Request $request, int $id): JsonResponse
    {
        $user = User::where('user_type', 'marketer')->findOrFail($id);
        $profile = Profile::firstOrNew(['user_id' => $user->id]);
        if ($profile->exists && $profile->application_status === Profile::STATUS_APPROVED && !$user->banned) {
            return $this->fail('This partner is already approved.', null, 422);
        }
        if (MarketerDocument::missingNid($user->id)) {
            return $this->fail('Check the NID first: both sides must be given and verified before the account can be approved.', ['nid' => ['The NID is not verified.']], 422);
        }
        $profile->fill(['application_status' => Profile::STATUS_APPROVED, 'rejection_reason' => null,
            'reviewed_by' => $this->adminId($request), 'reviewed_at' => now()])->save();
        $user->update(['banned' => 0]);

        $this->email($user, 'Your Reseller Brain partner account is approved',
            "Hi {$user->name},\n\nYour partner application is approved. Sign in at " . rtrim((string) config('app.frontend_url', 'https://resellerbrain.com'), '/') . "/login with the email and password you registered with.\n\nWelcome to Reseller Brain!");

        return $this->ok('Partner approved', $this->present($user->fresh('marketerProfile')));
    }

    /** POST /admin/marketers/{id}/reject {reason} */
    public function reject(Request $request, int $id): JsonResponse
    {
        try {
            $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        } catch (ValidationException $e) {
            return $this->fail('Tell the applicant why it was not approved.', $e->errors(), 422);
        }
        $user = User::where('user_type', 'marketer')->findOrFail($id);
        $profile = Profile::where('user_id', $user->id)->first();
        if (!$profile || $profile->application_status !== Profile::STATUS_PENDING) {
            return $this->fail('Only a pending application can be rejected. Use Suspend for an active partner.', null, 422);
        }
        $profile->update(['application_status' => Profile::STATUS_REJECTED, 'rejection_reason' => trim($data['reason']),
            'reviewed_by' => $this->adminId($request), 'reviewed_at' => now()]);
        $user->update(['banned' => 1]);

        $this->email($user, 'About your Reseller Brain partner application',
            "Hi {$user->name},\n\nThank you for applying. We can't approve your partner application right now.\nReason: {$profile->rejection_reason}\n\nYou can reply to this email if you have questions.");

        return $this->ok('Application rejected', $this->present($user->fresh('marketerProfile')));
    }

    /** PATCH /admin/marketers/{id}/level {level: pro|mid|auto} */
    public function setLevel(Request $request, int $id): JsonResponse
    {
        try {
            $data = $request->validate(['level' => ['required', Rule::in(['pro', 'mid', 'auto'])]]);
        } catch (ValidationException $e) {
            return $this->fail('Choose Pro, Mid or Automatic.', $e->errors(), 422);
        }
        $user = User::where('user_type', 'marketer')->findOrFail($id);
        $profile = Profile::firstOrNew(['user_id' => $user->id]);
        if (!$profile->exists) {
            $profile->application_status = Profile::STATUS_APPROVED;
        }
        if ($data['level'] === 'auto') {
            $profile->level_source = 'auto';
            $profile->applyAutoLevel();
        } else {
            $profile->level_source = 'admin';
            $profile->level = $data['level'];
        }
        $profile->save();

        return $this->ok('Level saved. It sets the rate for orders delivered from now on.', $this->present($user->fresh('marketerProfile')));
    }

    /* ======================= Marketer ======================= */

    /** GET /marketer/profile */
    public function show(Request $request): JsonResponse
    {
        return $this->ok('Partner profile', $this->present($request->user()->load('marketerProfile')));
    }

    /** POST /marketer/profile (multipart) */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->normalizeLinks($request);
        try {
            $data = $request->validate($this->detailRules(creating: false) + [
                'remove_avatar' => ['nullable', 'boolean'],
                'remove_agency_logo' => ['nullable', 'boolean'],
            ], $this->detailMessages());
        } catch (ValidationException $e) {
            return $this->fail(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        }
        if ($error = $this->whatsappError($data['whatsapp'])) {
            return $this->fail($error, ['whatsapp' => [$error]], 422);
        }

        $profile = Profile::firstOrNew(['user_id' => $user->id]);
        if (!$profile->exists) {
            $profile->application_status = Profile::STATUS_APPROVED; // admin-created marketer filling in details
        }
        foreach (['avatar', 'agency_logo'] as $col) {
            if ($request->boolean("remove_{$col}") && $profile->{$col}) {
                Storage::disk('public')->delete($profile->{$col});
                $profile->{$col} = null;
            }
        }
        $this->fillDetails($profile, $request, $data, $user->id);
        $profile->save();
        $user->update(['name' => trim($data['name']), 'business_name' => $data['business_name'] ?? null]);

        return $this->ok('Profile saved', $this->present($user->fresh('marketerProfile')));
    }

    /* ======================= helpers ======================= */

    /**
     * People type links without "https://" ("nexomedia.agency", "facebook.com/page").
     * Add it so a correct link isn't rejected. An empty portfolio link is simply left out.
     */
    private function normalizeLinks(Request $request): void
    {
        foreach (['facebook_page', 'portfolio_url'] as $field) {
            if (!$request->has($field)) {
                continue;
            }
            $value = trim((string) $request->input($field));
            if ($value !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
                $value = 'https://' . ltrim($value, '/');
            }
            $request->merge([$field => $value === '' ? null : $value]);
        }
    }

    /** Plain-language errors, e.g. a photo above the server's upload limit (upload_max_filesize). */
    private function detailMessages(): array
    {
        $limit = ini_get('upload_max_filesize') ?: '2M';
        $tooBig = "is too large for our server (max {$limit}B). Please choose a smaller image.";
        $names = ['nid_front' => 'NID front side', 'nid_back' => 'NID back side', 'avatar' => 'Marketer photo', 'agency_logo' => 'Agency logo', 'campaign_screenshot' => 'Campaign screenshot'];
        $messages = [
            'facebook_page.url' => 'Enter your Facebook page link, for example facebook.com/yourpage.',
            'portfolio_url.url' => 'Enter a valid website link, for example yourwebsite.com, or leave it empty.',
        ];
        foreach ($names as $field => $name) {
            $messages["{$field}.uploaded"] = "{$name} {$tooBig}";
            $messages["{$field}.max"] = "{$name} must be 5 MB or smaller.";
            $messages["{$field}.image"] = "{$name} must be a JPG, PNG or WEBP image.";
            $messages["{$field}.mimes"] = "{$name} must be a JPG, PNG or WEBP image.";
        }
        foreach (MarketerDocument::REQUIRED as $field) {
            $messages["{$field}.required"] = "{$names[$field]} is needed: a clear photo or a PDF.";
            $messages["{$field}.mimes"] = "{$names[$field]} must be a JPG, PNG, WEBP or PDF file.";
        }

        return $messages;
    }

    private function detailRules(bool $creating): array
    {
        $image = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

        return array_filter([
            'name' => ['required', 'string', 'max:191'],
            'business_name' => ['nullable', 'string', 'max:191'],
            'email' => $creating ? ['required', 'email', 'max:191', 'unique:users,email'] : null,
            'password' => $creating ? ['required', 'string', 'min:6', 'max:100'] : null,
            'whatsapp' => ['required', 'string', 'max:32'],
            'facebook_page' => ['required', 'url', 'max:500'],
            'portfolio_url' => ['nullable', 'url', 'max:500'],
            'ad_spend_usd' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'campaigns_run' => ['required', 'integer', 'min:0', 'max:1000000'],
            'niche' => ['required', Rule::in(Profile::NICHES)],
            'campaign_type' => ['required', Rule::in(Profile::CAMPAIGN_TYPES)],
            'avatar' => $image,
            'agency_logo' => $image,
            'campaign_screenshot' => $image,
        ] + ($creating ? array_fill_keys(MarketerDocument::REQUIRED, ['required', ...PrivateFiles::RULES]) : []));
    }

    private function fillDetails(Profile $profile, Request $request, array $data, int $userId): void
    {
        foreach (['avatar', 'agency_logo', 'campaign_screenshot'] as $col) {
            if ($request->hasFile($col)) {
                if ($profile->{$col}) {
                    Storage::disk('public')->delete($profile->{$col});
                }
                $profile->{$col} = $request->file($col)->store("partner-profiles/{$userId}", 'public');
            }
        }
        $profile->fill([
            'whatsapp' => $this->normalizeMobile($data['whatsapp']),
            'facebook_page' => $data['facebook_page'],
            'portfolio_url' => $data['portfolio_url'] ?? null,
            'ad_spend_usd' => round((float) $data['ad_spend_usd'], 2),
            'campaigns_run' => (int) $data['campaigns_run'],
            'niche' => $data['niche'],
            'campaign_type' => $data['campaign_type'],
        ]);
        $profile->applyAutoLevel();
    }

    /** What the panels need: account, profile, level label and the rate it gives. */
    private function present(User $user): array
    {
        $p = $user->marketerProfile;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'business_name' => $user->business_name,
            'email' => $user->email,
            'suspended' => (bool) $user->banned && (!$p || $p->application_status === Profile::STATUS_APPROVED),
            'application_status' => $p?->application_status ?? Profile::STATUS_APPROVED,
            'rejection_reason' => $p?->rejection_reason,
            'level' => $p?->level,
            'level_label' => match ($p?->level) { 'pro' => 'Upper Level (Pro)', 'mid' => 'Mid Level', default => null },
            'level_source' => $p?->level_source ?? 'auto',
            'commission_rate' => $this->commissions->rateFor($user),
            'custom_rate' => $user->marketer_commission_rate !== null,
            'profile' => $p ? $p->only(['avatar', 'agency_logo', 'whatsapp', 'facebook_page', 'portfolio_url', 'ad_spend_usd',
                'campaigns_run', 'niche', 'campaign_type', 'campaign_screenshot', 'reviewed_at']) : null,
        ];
    }

    private function normalizeMobile(string $value): string
    {
        $digits = preg_replace('/\D+/', '', strtr($value, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));

        return preg_replace('/^880/', '0', $digits);
    }

    private function whatsappError(string $value): ?string
    {
        return preg_match('/^01[3-9]\d{8}$/', $this->normalizeMobile($value)) ? null : 'Enter a valid 11-digit WhatsApp number, e.g. 017XXXXXXXX.';
    }

    private function email(User $user, string $subject, string $body): void
    {
        try {
            Mail::raw($body, fn ($m) => $m->to($user->email)->subject($subject));
        } catch (\Throwable) {
            // Email failure must not undo the decision; the panel shows the status too.
        }
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function fail(string $message, mixed $errors = null, int $status = 400): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }
}
