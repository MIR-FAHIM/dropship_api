<?php

namespace App\Http\Controllers;

use App\Models\LoginError;
use App\Models\LoginSuccessLog;
use App\Models\User;
use App\Service\ActivityEventService;
use App\Service\Connector\ConnectorAuthService;
use App\Service\LoginAccountFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Sign in with ResellerBrain" for Claude. Claude sends the dropshipper to our page, they type their password
 * here (Claude never sees it), and Claude gets a key that can only read their own data.
 */
class ConnectorOAuthController extends Controller
{
    private const MAX_WRONG_PASSWORDS = 8;
    private const WRONG_PASSWORD_WINDOW = 900;

    public function __construct(private ConnectorAuthService $auth, private ActivityEventService $activity)
    {
    }

    /** GET /mcp/.well-known/oauth-protected-resource */
    public function resourceMetadata(): JsonResponse
    {
        return response()->json([
            'resource' => ConnectorAuthService::resourceUrl(),
            'authorization_servers' => [ConnectorAuthService::resourceUrl()],
            'scopes_supported' => [ConnectorAuthService::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'ResellerBrain',
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** GET /mcp/.well-known/openid-configuration (and oauth-authorization-server) */
    public function serverMetadata(): JsonResponse
    {
        $base = ConnectorAuthService::resourceUrl();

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
        if (!is_array($uris) || $uris === [] || collect($uris)->contains(fn ($u) => !is_string($u) || !ConnectorAuthService::redirectAllowed($u))) {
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
            return $this->page(['problem' => $problem], 400);
        }

        return $this->page(['fields' => $this->flowFields($request)]);
    }

    /** POST /mcp/oauth/authorize */
    public function signIn(Request $request): Response
    {
        if ($problem = $this->requestProblem($request)) {
            return $this->page(['problem' => $problem], 400);
        }
        $fields = $this->flowFields($request);
        if ($request->input('action') === 'cancel') {
            return $this->backToClaude($fields, ['error' => 'access_denied']);
        }

        $login = is_string($request->input('login')) ? trim($request->input('login')) : '';
        $password = is_string($request->input('password')) ? $request->input('password') : '';
        $show = fn (string $error, int $status) => $this->page(['fields' => $fields, 'error' => $error, 'login' => mb_substr($login, 0, 191)], $status);
        if ($login === '' || $password === '' || mb_strlen($login) > 191 || mb_strlen($password) > 191) {
            return $show('মোবাইল নম্বর বা ইমেইল এবং পাসওয়ার্ড দিন।', 422);
        }

        $isEmail = str_contains($login, '@');
        $limitKey = 'connector-login:' . hash('sha256', $isEmail ? mb_strtolower($login) : substr(preg_replace('/\D+/', '', $login), -10));
        if (RateLimiter::tooManyAttempts($limitKey, self::MAX_WRONG_PASSWORDS)) {
            return $show('অনেকবার ভুল হয়েছে। ১৫ মিনিট পরে আবার চেষ্টা করুন।', 429);
        }

        $user = LoginAccountFinder::find($isEmail ? $login : null, $isEmail ? null : $login, $password, 'dropshipper');
        if (!$user || !Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($limitKey, self::WRONG_PASSWORD_WINDOW);
            $this->logFailure($request, $user, 'Claude connector: wrong login', 'পাসওয়ার্ড ভুল');

            return $show('মোবাইল/ইমেইল বা পাসওয়ার্ড সঠিক নয়।', 401);
        }
        if (!ConnectorAuthService::mayConnect($user)) {
            $this->logFailure($request, $user, 'Claude connector: account not allowed', 'অ্যাকাউন্ট চালু নেই');

            return $show($user->user_type === 'dropshipper'
                ? 'আপনার অ্যাকাউন্ট এখনো চালু হয়নি বা বন্ধ আছে। সাপোর্টে যোগাযোগ করুন।'
                : 'শুধু ড্রপশিপার অ্যাকাউন্ট Claude-এর সাথে যুক্ত করা যায়।', 403);
        }

        RateLimiter::clear($limitKey);
        $code = $this->auth->issueCode($user, $fields['redirect_uri'], $fields['code_challenge']);
        $this->logSuccess($request, $user);

        return $this->backToClaude($fields, ['code' => $code]);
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
            'authorization_code' => $this->auth->exchangeCode($value('code'), $value('code_verifier'), $value('redirect_uri')),
            'refresh_token' => $this->auth->refresh($value('refresh_token')),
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
            $this->auth->revokeToken($request->input('token'));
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
            && ConnectorAuthService::redirectAllowed($request->input('redirect_uri'))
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
            || (is_string($resource) && rtrim($resource, '/') === ConnectorAuthService::resourceUrl());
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

    private function page(array $data, int $status = 200): Response
    {
        $uri = $data['fields']['redirect_uri'] ?? null;

        return response()->view('connector.authorize', $data + [
            'fields' => [], 'problem' => null, 'error' => null, 'login' => '',
            'returnHost' => $uri ? parse_url($uri, PHP_URL_HOST) : null,
            'isLocal' => ConnectorAuthService::isLocalRedirect($uri),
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

    private function logSuccess(Request $request, User $user): void
    {
        try {
            LoginSuccessLog::create(['user_id' => $user->id, 'user_type' => $user->user_type, 'role' => $user->role, 'login_type' => 'claude_connector',
                'url' => $request->url(), 'method' => 'POST', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                'logged_in_at' => now(), 'created_at' => now()]);
        } catch (\Throwable $e) {
            // logging must not break the sign-in
        }
    }
}
