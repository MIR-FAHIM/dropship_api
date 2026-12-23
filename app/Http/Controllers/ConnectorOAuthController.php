<?php

namespace App\Http\Controllers;

use App\Models\ConnectorAdmin;
use App\Models\ConnectorAdminLog;
use App\Models\LoginError;
use App\Models\LoginSuccessLog;
use App\Models\User;
use App\Service\ActivityEventService;
use App\Service\Connector\ConnectorAudience;
use App\Service\Connector\ConnectorAuthService;
use App\Service\LoginAccountFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Sign in with ResellerBrain" for Claude. Claude sends the dropshipper to our page, they type their password
 * here (Claude never sees it), and Claude gets a key that can only read their own data. The same code serves the
 * admin connector (/api/mcp-admin): only listed admins, and also a 6-digit code from their authenticator app.
 */
class ConnectorOAuthController extends Controller
{
    private const MAX_WRONG_PASSWORDS = 8;
    private const WRONG_PASSWORD_WINDOW = 900;

    public function __construct(private ConnectorAuthService $auth, private ActivityEventService $activity)
    {
    }

    /** GET /mcp/.well-known/oauth-protected-resource */
    public function resourceMetadata(Request $request): JsonResponse
    {
        return response()->json([
            'resource' => ConnectorAudience::of($request)->resourceUrl(),
            'authorization_servers' => [ConnectorAudience::of($request)->resourceUrl()],
            'scopes_supported' => [ConnectorAuthService::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => ConnectorAudience::of($request) === ConnectorAudience::Admin ? 'ResellerBrain Admin' : 'ResellerBrain',
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** GET /mcp/.well-known/openid-configuration (and oauth-authorization-server) */
    public function serverMetadata(Request $request): JsonResponse
    {
        $base = ConnectorAudience::of($request)->resourceUrl();

        return response()->json([
            'issuer' => $base,
            'authorization_endpoint' => "{$base}/oauth/authorize",
            'token_endpoint' => "{$base}/oauth/token",
            'registration_endpoint' => "{$base}/oauth/register",
            'revocation_endpoint' => "{$base}/oauth/revoke",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [ConnectorAuthService::SCOPE],
            // Required by the OpenID discovery format; we issue no ID tokens, so the key list is empty.
            'jwks_uri' => "{$base}/oauth/jwks",
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** GET /mcp/oauth/jwks */
    public function jwks(): JsonResponse
    {
        return response()->json(['keys' => []]);
    }

    /**
     * POST /mcp/oauth/register. Every caller gets the same public client: what protects the sign-in is the
     * fixed list of return addresses, so there is nothing to store per registration.
     */
    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');
        $audience = ConnectorAudience::of($request);
        if (!is_array($uris) || $uris === [] || collect($uris)->contains(fn ($u) => !is_string($u) || !ConnectorAuthService::redirectAllowed($u, $audience))) {
            return $this->oauthError('invalid_redirect_uri', 'Only Claude can connect to ResellerBrain.');
        }

        return response()->json([
            'client_id' => ConnectorAuthService::CLIENT_ID,
            'client_name' => 'Claude',
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => ConnectorAuthService::SCOPE,
        ], 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** GET /mcp/oauth/authorize */
    public function showSignIn(Request $request): Response
    {
        if ($problem = $this->requestProblem($request)) {
            return $this->page($request, ['problem' => $problem], 400);
        }

        return $this->page($request, ['fields' => $this->flowFields($request)]);
    }

    /** POST /mcp/oauth/authorize */
    public function signIn(Request $request): Response
    {
        if ($problem = $this->requestProblem($request)) {
            return $this->page($request, ['problem' => $problem], 400);
        }
        $fields = $this->flowFields($request);
        if ($request->input('action') === 'cancel') {
            return $this->backToClaude($fields, ['error' => 'access_denied']);
        }

        $login = is_string($request->input('login')) ? trim($request->input('login')) : '';
        $password = is_string($request->input('password')) ? $request->input('password') : '';
        $show = fn (string $error, int $status) => $this->page($request, ['fields' => $fields, 'error' => $error, 'login' => mb_substr($login, 0, 191)], $status);
        if ($login === '' || $password === '' || mb_strlen($login) > 191 || mb_strlen($password) > 191) {
            return $show('মোবাইল নম্বর বা ইমেইল এবং পাসওয়ার্ড দিন।', 422);
        }

        $isEmail = str_contains($login, '@');
        $audience = ConnectorAudience::of($request);
        $limitKey = ($audience === ConnectorAudience::Admin ? 'connector-admin-login:' : 'connector-login:') . hash('sha256', $isEmail ? mb_strtolower($login) : substr(preg_replace('/\D+/', '', $login), -10));
        if (RateLimiter::tooManyAttempts($limitKey, self::MAX_WRONG_PASSWORDS)) {
            return $show('অনেকবার ভুল হয়েছে। ১৫ মিনিট পরে আবার চেষ্টা করুন।', 429);
        }

        $user = LoginAccountFinder::find($isEmail ? $login : null, $isEmail ? null : $login, $password, $audience->value);
        if ($audience === ConnectorAudience::Admin) {
            return $this->signInAdmin($request, $user, $password, $fields, $limitKey, $show);
        }
        if (!$user || !Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($limitKey, self::WRONG_PASSWORD_WINDOW);
            $this->logFailure($request, $user, 'Claude connector: wrong login', 'পাসওয়ার্ড ভুল');

            return $show('মোবাইল/ইমেইল বা পাসওয়ার্ড সঠিক নয়।', 401);
        }
        if (!$audience->mayConnect($user)) {
            $this->logFailure($request, $user, 'Claude connector: account not allowed', 'অ্যাকাউন্ট চালু নেই');

            return $show($user->user_type === 'dropshipper'
                ? 'আপনার অ্যাকাউন্ট এখনো চালু হয়নি বা বন্ধ আছে। সাপোর্টে যোগাযোগ করুন।'
                : 'শুধু ড্রপশিপার অ্যাকাউন্ট Claude-এর সাথে যুক্ত করা যায়।', 403);
        }

        RateLimiter::clear($limitKey);
        $code = $this->auth->issueCode($user, $fields['redirect_uri'], $fields['code_challenge'], $audience);
        $this->logSuccess($request, $user, 'claude_connector');

        return $this->backToClaude($fields, ['code' => $code]);
    }

    /**
     * Password and authenticator code must both be right, and the account must be on the list. Every failure gives
     * the same answer, so nobody can find out which part was wrong or who is on the list.
     */
    private function signInAdmin(Request $request, ?User $user, string $password, array $fields, string $limitKey, \Closure $show): Response
    {
        $code = is_string($request->input('otp')) ? $request->input('otp') : '';
        $audience = ConnectorAudience::Admin;
        $problem = match (true) {
            !$user || !Hash::check($password, (string) $user->password) => 'wrong login',
            !$audience->mayConnect($user) => 'account not on the list',
            !ConnectorAdmin::where('user_id', $user->id)->first()?->useCode($code) => 'wrong code',
            default => null,
        };
        if ($problem) {
            RateLimiter::hit($limitKey, self::WRONG_PASSWORD_WINDOW);
            ConnectorAdminLog::note($user?->id, 'sign-in refused', $problem, $request->ip());

            return $show('তথ্য সঠিক নয়, অথবা এই অ্যাকাউন্টের অনুমতি নেই। কোডটি একবারই কাজ করে; নতুন কোড এলে আবার চেষ্টা করুন।', 401);
        }

        RateLimiter::clear($limitKey);
        $answer = $this->auth->issueCode($user, $fields['redirect_uri'], $fields['code_challenge'], $audience);
        ConnectorAdminLog::note($user->id, 'signed in', null, $request->ip());
        $this->logSuccess($request, $user, 'claude_admin_connector');

        return $this->backToClaude($fields, ['code' => $answer]);
    }

    /** POST /mcp/oauth/token */
    public function token(Request $request): JsonResponse
    {
        $value = fn (string $key) => is_string($request->input($key)) ? $request->input($key) : '';

        if ($value('client_id') !== '' && $value('client_id') !== ConnectorAuthService::CLIENT_ID) {
            return $this->oauthError('invalid_client', 'Unknown client.', 401);
        }
        if (!$this->resourceMatches($request)) {
            return $this->oauthError('invalid_target', 'This key would be for another address.');
        }

        $keys = match ($value('grant_type')) {
            'authorization_code' => $this->auth->exchangeCode($value('code'), $value('code_verifier'), $value('redirect_uri'), ConnectorAudience::of($request)),
            'refresh_token' => $this->auth->refresh($value('refresh_token'), ConnectorAudience::of($request)),
            default => false,
        };
        if ($keys === false) {
            return $this->oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }

        return $keys
            ? response()->json($keys, 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'])
            : $this->oauthError('invalid_grant', 'The code or key is wrong, used or expired. Connect ResellerBrain again.');
    }

    /** POST /mcp/oauth/revoke. Always answers 200, as the standard asks. */
    public function revoke(Request $request): JsonResponse
    {
        if (is_string($request->input('token')) && $request->input('token') !== '') {
            $this->auth->revokeToken($request->input('token'), ConnectorAudience::of($request));
        }

        return response()->json((object) [], 200, ['Cache-Control' => 'no-store']);
    }

    /** Problems we must show here instead of sending the person to an address we do not trust. */
    private function requestProblem(Request $request): ?string
    {
        foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource'] as $key) {
            if ($request->input($key) !== null && !is_string($request->input($key))) {
                return 'লিংকটি সঠিক নয়। Claude থেকে আবার চেষ্টা করুন।';
            }
        }
        $ok = $request->input('client_id') === ConnectorAuthService::CLIENT_ID
            && ConnectorAuthService::redirectAllowed($request->input('redirect_uri'), ConnectorAudience::of($request))
            && $request->input('response_type') === 'code'
            && $request->input('code_challenge_method') === 'S256'
            && preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) $request->input('code_challenge'))
            && strlen((string) $request->input('state')) <= 4000
            && $this->resourceMatches($request);

        return $ok ? null : 'লিংকটি সঠিক নয় বা অসম্পূর্ণ। Claude থেকে আবার চেষ্টা করুন।';
    }

    private function resourceMatches(Request $request): bool
    {
        $resource = $request->input('resource');

        return $resource === null || $resource === ''
            || (is_string($resource) && rtrim($resource, '/') === ConnectorAudience::of($request)->resourceUrl());
    }

    private function flowFields(Request $request): array
    {
        return array_map('strval', $request->only(['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource']));
    }

    private function backToClaude(array $fields, array $answer): Response
    {
        if (($fields['state'] ?? '') !== '') {
            $answer['state'] = $fields['state'];
        }

        return redirect()->away($fields['redirect_uri'] . '?' . http_build_query($answer), 302, $this->pageHeaders());
    }

    private function page(Request $request, array $data, int $status = 200): Response
    {
        $audience = ConnectorAudience::of($request);
        $uri = $data['fields']['redirect_uri'] ?? null;

        return response()->view('connector.authorize', $data + [
            'fields' => [], 'problem' => null, 'error' => null, 'login' => '',
            'returnHost' => $uri ? parse_url($uri, PHP_URL_HOST) : null,
            'isLocal' => ConnectorAuthService::isLocalRedirect($uri),
            'isAdmin' => $audience === ConnectorAudience::Admin,
            'action' => $audience->resourceUrl() . '/oauth/authorize',
        ], $status, $this->pageHeaders());
    }

    /** No framing (click tricks), no scripts, no caching, and the code never leaks through the referrer. */
    private function pageHeaders(): array
    {
        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src https://resellerbrain.com; base-uri 'none'; frame-ancestors 'none'; "
                . "form-action 'self' https://claude.ai https://claude.com http://localhost:* http://127.0.0.1:*",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
        ];
    }

    private function oauthError(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }

    private function logFailure(Request $request, ?User $user, string $message, string $reason): void
    {
        if ($user?->user_type === 'dropshipper') {
            $this->activity->record($user, 'claude.connect_failed', $reason);
        }
        try {
            LoginError::create(['user_id' => $user?->id, 'level' => 'warning', 'message' => $message, 'url' => $request->url(), 'method' => 'POST',
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now()]);
        } catch (\Throwable $e) {
            // logging must not break the sign-in
        }
    }

    private function logSuccess(Request $request, User $user, string $type): void
    {
        try {
            LoginSuccessLog::create(['user_id' => $user->id, 'user_type' => $user->user_type, 'role' => $user->role, 'login_type' => $type,
                'url' => $request->url(), 'method' => 'POST', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                'logged_in_at' => now(), 'created_at' => now()]);
        } catch (\Throwable $e) {
            // logging must not break the sign-in
        }
    }
}
