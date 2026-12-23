<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use App\Models\ApiToken;
use App\Models\LoginError;
use App\Models\LoginSuccessLog;
use App\Models\PasswordResetCode;
use App\Service\ApiTokenService;
use App\Service\MuthobartaSmsService;
use Illuminate\Support\Carbon;

class AuthController extends Controller
{
    private function maskSensitive(array $payload): array
    {
        unset($payload['password'], $payload['password_confirmation']);
        return $payload;
    }

    private function storeLoginError(Request $request, string $message, ?User $user = null, string $level = 'warning', ?\Throwable $exception = null, array $validationErrors = []): void
    {
        try {
            $payload = array_filter($request->only(['email', 'phone', 'remember', 'expires_in_days', 'name']), 'is_scalar');
            $requestData = $validationErrors ? ['payload' => $payload, 'validation_errors' => $validationErrors] : $payload;

            LoginError::create([
                'user_id' => $user?->id,
                'level' => $level,
                'message' => $message,
                'file' => $exception?->getFile(),
                'line' => $exception?->getLine(),
                'url' => $request->url(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_data' => json_encode($requestData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Avoid breaking authentication flow if logging fails.
        }
    }

    private function storeLoginSuccess(Request $request, User $user, ?ApiToken $token = null, string $loginType = 'login'): void
    {
        try {
            LoginSuccessLog::create([
                'user_id' => $user->id,
                'user_type' => $user->user_type,
                'role' => $user->role,
                'login_type' => $loginType,
                'token_id' => $token?->id,
                'token_name' => $token?->name,
                'token_expires_at' => $token?->expires_at,
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_data' => json_encode($this->maskSensitive($request->all()), JSON_UNESCAPED_UNICODE),
                'logged_in_at' => now(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Avoid breaking authentication flow if success logging fails.
        }
    }

    private function normalizePhoneForSms(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (!$digits) {
            return null;
        }

        if (str_starts_with($digits, '880')) {
            return $digits;
        }

        if (str_starts_with($digits, '0')) {
            return '88' . $digits;
        }

        if (strlen($digits) === 10) {
            return '880' . $digits;
        }

        return $digits;
    }

    private function maskPhone(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        $length = strlen($digits);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', max(0, $length - 4)) . substr($digits, -4);
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    /**
     * POST /auth/login
     */
    public function login(Request $request)
    {
        $user = null;

        try {
            $validated = $request->validate([
                'email' => ['nullable', 'email', 'required_without:phone'],
                'phone' => ['nullable', 'string', 'required_without:email'],
                'password' => ['required', 'string', 'min:4'],
                'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
                'name' => ['nullable', 'string', 'max:255'],
                'device_token' => ['nullable', 'string', 'max:255'],
                // Which login page this is; only decides between accounts that share a phone number.
                'account_type' => ['nullable', 'string', 'max:30'],
            ]);

            if (!empty($validated['email'])) {
                $user = User::where('email', $validated['email'])->first();
            } elseif (!empty($validated['phone'])) {
                $rawPhone = trim($validated['phone']);
                $digits = preg_replace('/\D+/', '', $rawPhone);

                $local = preg_replace('/^88/', '', $digits);
                $local = preg_replace('/^0/', '', $local);

                $variants = array_filter(array_unique([
                    $rawPhone,
                    $digits,
                    '+88' . '0' . $local,
                    '+88' . $local,
                    '88' . '0' . $local,
                    '88' . $local,
                    '0' . $local,
                    $local,
                ]));

                // Phone numbers are not unique: use the account this password belongs to. If it fits
                // several, take an active one, then the type this login page is for, then the oldest.
                $accounts = User::whereIn('phone', $variants)->orderBy('id')->limit(10)->get();
                $type = $validated['account_type'] ?? null;
                $user = $accounts
                    ->filter(fn (User $u) => Hash::check($validated['password'], $u->password))
                    ->sortBy([
                        fn (User $a, User $b) => (int) $a->banned <=> (int) $b->banned,
                        fn (User $a, User $b) => ($b->user_type === $type) <=> ($a->user_type === $type),
                        fn (User $a, User $b) => $a->id <=> $b->id,
                    ])
                    ->first() ?? $accounts->first();
            }

            if (!$user) {
                $reason = !empty($validated['email'])
                    ? 'No account found for this email address'
                    : 'No account found for this phone number';
                $this->storeLoginError($request, $reason);
                return $this->failed('Invalid credentials', null, 401);
            }

            if (!Hash::check($validated['password'], $user->password)) {
                $this->storeLoginError($request, 'Incorrect password', $user);
                return $this->failed('Invalid credentials', null, 401);
            }

            // Admin → Settings → Auto approval turned on after this account registered:
            // a never-reviewed account is approved now and signs in.
            if ($user->banned == 1 && app(\App\Service\AutoApprovalService::class)->approveAtLogin($user)) {
                $user->refresh();
            }

            // Partner Portal F8: a partner application that isn't approved yet gets a clear answer.
            if ($user->user_type === 'marketer' && $user->banned == 1) {
                $application = \App\Models\MarketerProfile::where('user_id', $user->id)->first(['application_status', 'rejection_reason']);
                if ($application?->application_status === \App\Models\MarketerProfile::STATUS_PENDING) {
                    $this->storeLoginError($request, 'Partner application pending', $user);
                    return $this->failed('Your partner application is under review. We will email you when it is approved.', ['application_status' => 'pending'], 403);
                }
                if ($application?->application_status === \App\Models\MarketerProfile::STATUS_REJECTED) {
                    $this->storeLoginError($request, 'Partner application rejected', $user);
                    return $this->failed('Your partner application was not approved.' . ($application->rejection_reason ? " Reason: {$application->rejection_reason}" : ''), ['application_status' => 'rejected'], 403);
                }
            }

            // Check if user is banned (not activated)
            if (isset($user->banned) && $user->banned == 1) {
                $this->storeLoginError($request, 'Account inactive or banned', $user);
                return $this->failed('You need to activate your account', null, 403);
            }

            if (!empty($validated['device_token'])) {
                $user->device_token = $validated['device_token'];
                $user->save();
            }

            $scopes = ['basic'];
            if ($user->user_type === 'dropshipper') {
                $scopes[] = 'marketer-client-consent';
            }
            if ($user->role === 'admin') {
                $scopes[] = 'admin';
            }

            $days = $validated['expires_in_days'] ?? 30;
            $name = $validated['name'] ?? 'login-token';

            $created = ApiTokenService::create($user, $scopes, $days, $name);
            $this->storeLoginSuccess($request, $user, $created['token'], 'login');

            return $this->success('Login successful', [
                'token' => $created['plain'],
                'token_type' => 'Bearer',
                'expires_at' => $created['token']->expires_at,
                'token_id' => $created['token']->id,
                'user_type' => $user->user_type,
                'user' => $user,
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->storeLoginError($request, 'Login validation failed', validationErrors: $e->errors());
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            $this->storeLoginError($request, 'Login failed with server error: '.$e::class, $user, 'error', $e);
            return $this->failed('Something went wrong', null, 500);
        }
    }

    /**
     * POST /auth/forgot-password
     */
    public function forgotPassword(Request $request, MuthobartaSmsService $smsService)
    {
        try {
            $validated = $request->validate([
                'email' => ['required', 'email'],
            ]);

            $user = User::where('email', $validated['email'])->first();

            if (!$user) {
                return $this->failed('User not found with this email', null, 404);
            }

            if (isset($user->banned) && (int) $user->banned === 1) {
                return $this->failed('You need to activate your account', null, 403);
            }

            $phone = $this->normalizePhoneForSms($user->phone);

            if (!$phone) {
                return $this->failed('No mobile number found for this email', null, 422);
            }

            $dailySentCount = PasswordResetCode::where('phone', $phone)
                ->whereNotNull('sms_sent_at')
                ->whereDate('sms_sent_at', Carbon::today())
                ->count();

            if ($dailySentCount >= 3) {
                return $this->failed('Daily password reset OTP limit reached for this mobile number', null, 429);
            }

            $recentCodeCount = PasswordResetCode::where('user_id', $user->id)
                ->where('created_at', '>=', Carbon::now()->subMinutes(2))
                ->count();

            if ($recentCodeCount >= 1) {
                return $this->failed('Please wait before requesting another OTP', null, 429);
            }

            PasswordResetCode::where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            $code = (string) random_int(100000, 999999);
            $expiresAt = Carbon::now()->addMinutes(10);

            $resetCode = PasswordResetCode::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'phone' => $phone,
                'code_hash' => Hash::make($code),
                'expires_at' => $expiresAt,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $message = "Your password reset OTP is {$code}. It will expire in 10 minutes.";
            $smsResult = $smsService->send($phone, $message, 'password_reset');

            if (!$smsResult['success']) {
                $resetCode->update(['used_at' => now()]);

                return $this->failed('Could not send password reset OTP', [
                    'sms_error' => $smsResult['body'],
                ], $smsResult['status'] ?: 500);
            }

            $resetCode->update(['sms_sent_at' => now()]);

            return $this->success('Password reset OTP sent successfully', [
                'email' => $user->email,
                'phone' => $this->maskPhone($phone),
                'expires_at' => $expiresAt,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /auth/reset-password
     */
    public function resetPassword(Request $request)
    {
        try {
            $validated = $request->validate([
                'email' => ['required', 'email'],
                'otp' => ['required_without:code', 'nullable', 'digits:6'],
                'code' => ['required_without:otp', 'nullable', 'digits:6'],
                'password' => ['required', 'string', 'min:6', 'confirmed'],
            ]);

            $user = User::where('email', $validated['email'])->first();

            if (!$user) {
                return $this->failed('User not found with this email', null, 404);
            }

            if (isset($user->banned) && (int) $user->banned === 1) {
                return $this->failed('You need to activate your account', null, 403);
            }

            $code = $validated['otp'] ?? $validated['code'];
            $resetCode = PasswordResetCode::where('user_id', $user->id)
                ->where('email', $user->email)
                ->whereNull('used_at')
                ->latest()
                ->first();

            if (!$resetCode) {
                return $this->failed('Invalid or expired OTP', null, 400);
            }

            if (Carbon::now()->greaterThan($resetCode->expires_at)) {
                $resetCode->update(['used_at' => now()]);

                return $this->failed('OTP expired', null, 400);
            }

            if ($resetCode->attempts >= 5) {
                $resetCode->update(['used_at' => now()]);

                return $this->failed('Too many invalid OTP attempts', null, 429);
            }

            if (!Hash::check($code, $resetCode->code_hash)) {
                $resetCode->increment('attempts');

                return $this->failed('Invalid OTP', null, 400);
            }

            $user->password = Hash::make($validated['password']);
            $user->save();

            $resetCode->update(['used_at' => now()]);

            ApiToken::where('user_id', $user->id)->update(['is_revoked' => true]);

            \App\Models\PasswordChangeLog::record($user, null, \App\Models\PasswordChangeLog::TYPE_OTP_RESET, $request, 'SMS OTP');

            return $this->success('Password reset successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
   /**
     * POST /auth/login-as-vendor
     * Checks if a vendor exists by email or phone (no password required)
     */
    public function loginAsVendor(Request $request)
    {
        try {
            $validated = $request->validate([
                'email' => ['nullable', 'email', 'required_without:phone'],
                'phone' => ['nullable', 'string', 'required_without:email'],
                'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
                'name' => ['nullable', 'string', 'max:255'],
            ]);

            $user = null;

            if (!empty($validated['email'])) {
                $user = User::where('email', $validated['email'])->where('user_type', 'vendor')->first();
            } elseif (!empty($validated['phone'])) {
                $rawPhone = trim($validated['phone']);
                $digits = preg_replace('/\D+/', '', $rawPhone);

                $local = preg_replace('/^88/', '', $digits);
                $local = preg_replace('/^0/', '', $local);

                $variants = array_filter(array_unique([
                    $rawPhone,
                    $digits,
                    '+88' . '0' . $local,
                    '+88' . $local,
                    '88' . '0' . $local,
                    '88' . $local,
                    '0' . $local,
                    $local,
                ]));

                $user = User::whereIn('phone', $variants)->where('user_type', 'vendor')->first();
            }

            if (!$user) {
                return $this->failed('Vendor not found', null, 404);
            }

            // Optionally, check if vendor is banned
            if (isset($user->banned) && $user->banned == 1) {
                return $this->failed('Vendor account is not active', null, 403);
            }

            $scopes = ['basic'];
            if ($user->role === 'admin') {
                $scopes[] = 'admin';
            }

            $days = $validated['expires_in_days'] ?? 30;
            $name = $validated['name'] ?? 'login-vendor-token';

            $created = ApiTokenService::create($user, $scopes, $days, $name);
            $this->storeLoginSuccess($request, $user, $created['token'], 'login_as_vendor');

            return $this->success('Login successful', [
                'token' => $created['plain'],
                'token_type' => 'Bearer',
                'expires_at' => $created['token']->expires_at,
                'token_id' => $created['token']->id,
                'user' => $user,
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }



    /**
     * POST /auth/login-as-dropshipper
     * Admin impersonation for dropshippers (no password required).
     * Accepts: id, user_id, email, or phone.
     */
    public function loginAsDropshipper(Request $request)
    {
        try {
            $admin = $request->attributes->get('api_user');

            if (!$admin) {
                return $this->failed('Unauthenticated', null, 401);
            }

            if ($admin->role !== 'admin' && $admin->user_type !== 'admin') {
                return $this->failed('Unauthorized. Admin access required.', null, 403);
            }

            $validated = $request->validate([
                'id' => ['nullable', 'integer'],
                'user_id' => ['nullable', 'integer'],
                'email' => ['nullable', 'email'],
                'phone' => ['nullable', 'string', 'max:50'],
                'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
                'name' => ['nullable', 'string', 'max:255'],
            ]);

            $targetId = $validated['id'] ?? $validated['user_id'] ?? null;
            $email = $validated['email'] ?? null;
            $phone = $validated['phone'] ?? null;

            if (empty($targetId) && empty($email) && empty($phone)) {
                return $this->failed('Please provide id, user_id, email, or phone', null, 422);
            }

            $query = User::where(function ($q) {
                $q->where('user_type', 'dropshipper')
                  ->orWhere('role', 'dropshipper');
            });

            if (!empty($targetId)) {
                $query->where('id', $targetId);
            } elseif (!empty($email)) {
                $query->where('email', $email);
            } elseif (!empty($phone)) {
                $rawPhone = trim($phone);
                $digits = preg_replace('/\D+/', '', $rawPhone);

                $local = preg_replace('/^88/', '', $digits);
                $local = preg_replace('/^0/', '', $local);

                $variants = array_filter(array_unique([
                    $rawPhone,
                    $digits,
                    '+88' . '0' . $local,
                    '+88' . $local,
                    '88' . '0' . $local,
                    '88' . $local,
                    '0' . $local,
                    $local,
                ]));

                $query->whereIn('phone', $variants);
            }

            $user = $query->first();

            if (!$user) {
                return $this->failed('Dropshipper not found', null, 404);
            }

            // Check if dropshipper is banned (not active)
            if (isset($user->banned) && $user->banned == 1 && !$request->boolean('force')) {
                return $this->failed('Dropshipper account is not active', null, 403);
            }

            $scopes = ['basic'];
            if ($user->role === 'admin') {
                $scopes[] = 'admin';
            }

            $days = $validated['expires_in_days'] ?? 30;
            $tokenName = $validated['name'] ?? 'login-dropshipper-token';

            $created = ApiTokenService::create($user, $scopes, $days, $tokenName);
            $this->storeLoginSuccess($request, $user, $created['token'], 'login_as_dropshipper');

            return $this->success('Login successful', [
                'token' => $created['plain'],
                'token_type' => 'Bearer',
                'expires_at' => $created['token']->expires_at,
                'token_id' => $created['token']->id,
                'user' => $user,
                'impersonated_by' => [
                    'id' => $admin->id,
                    'name' => $admin->name,
                    'email' => $admin->email,
                ],
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /auth/logout
     */
    public function logout(Request $request)
    {
        try {
            $apiToken = $request->attributes->get('api_token');

            if (!$apiToken) {
                return $this->failed('API token missing', null, 401);
            }

            $apiToken->update(['is_revoked' => true]);

            return $this->success('Logged out successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /auth/tokens
     * List all tokens for the authenticated user
     */
    public function listTokens(Request $request)
    {
        try {
            $user = $request->attributes->get('api_user');

            if (!$user) {
                return $this->failed('Not authenticated', null, 401);
            }

            $tokens = ApiToken::where('user_id', $user->id)->get();

            return $this->success('Tokens fetched', $tokens);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /auth/tokens/{id}
     * Revoke a token by id (must belong to the authenticated user)
     */
    public function revokeToken(Request $request, $id)
    {
        try {
            $user = $request->attributes->get('api_user');

            if (!$user) {
                return $this->failed('Not authenticated', null, 401);
            }

            $token = ApiToken::find($id);

            if (!$token) {
                return $this->failed('Token not found', null, 404);
            }

            if ($token->user_id !== $user->id) {
                return $this->failed('Forbidden', null, 403);
            }

            $token->update(['is_revoked' => true]);

            return $this->success('Token revoked');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /auth/check-admin
     * Verifies that the authenticated user has admin panel access.
     */
    public function checkAdmin(Request $request)
    {
        try {
            $user = $request->attributes->get('api_user') ?? $request->user();

            if (!$user) {
                return $this->failed('Unauthenticated', null, 401);
            }

            if (isset($user->banned) && (int) $user->banned === 1) {
                return $this->failed('Your account is deactivated or banned', null, 403);
            }

            $roles = array_filter([
                strtolower((string) ($user->user_type ?? '')),
                strtolower((string) ($user->role ?? '')),
            ]);

            $allowedAdminRoles = ['admin', 'superadmin', 'product manager'];

            if (!array_intersect($roles, $allowedAdminRoles)) {
                return $this->failed('Unauthorized: Admin access required', null, 403);
            }

            return $this->success('Admin access verified', [
                'user' => $user,
                'is_admin' => true,
                'role' => $user->role,
                'user_type' => $user->user_type,
            ], 200);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
