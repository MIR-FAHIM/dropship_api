<?php

namespace App\Service\Connector;

use App\Models\ConnectorAdminLog;
use App\Models\ConnectorGrant;
use App\Models\User;
use App\Service\ActivityEventService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sign-in for the Claude connector (OAuth 2.1, code + PKCE). The keys are separate from the website's
 * login tokens: they only open the connector address they were made for (ConnectorAudience), which only reads.
 * Only hashes are stored.
 */
class ConnectorAuthService
{
    public const CLIENT_ID = 'claude';
    public const SCOPE = 'read';
    public const ACCESS_SECONDS = 3600;

    private const CODE_MINUTES = 5;

    /** If Claude lost our answer it may send the same refresh key again this soon; later it counts as stolen. */
    private const RETRY_SECONDS = 60;

    private const CLAUDE_CALLBACKS = [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ];

    public function __construct(private ActivityEventService $activity)
    {
    }

    /** Claude's own callback, or (dropshippers only) a program on the user's own computer. Nothing else gets a code. */
    public static function redirectAllowed(?string $uri, ConnectorAudience $audience): bool
    {
        return in_array($uri, self::CLAUDE_CALLBACKS, true) || ($audience === ConnectorAudience::Dropshipper && self::isLocalRedirect($uri));
    }

    public static function isLocalRedirect(?string $uri): bool
    {
        return (bool) preg_match('#^http://(localhost|127\.0\.0\.1)(:\d{1,5})?/(oauth/)?callback$#D', (string) $uri);
    }

    public function issueCode(User $user, string $redirectUri, string $challenge, ConnectorAudience $audience): string
    {
        // Old sign-ins that were never finished or have run out.
        ConnectorGrant::where('user_id', $user->id)->where(fn ($q) => $q
            ->where(fn ($w) => $w->whereNull('code_used_at')->where('code_expires_at', '<', now()))
            ->orWhere('refresh_expires_at', '<', now()))->delete();

        $code = 'rbc_code_' . Str::random(48);
        ConnectorGrant::create([
            'user_id' => $user->id,
            'audience' => $audience,
            'password_mark' => self::passwordMark($user),
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'code_hash' => hash('sha256', $code),
            'code_expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ]);

        return $code;
    }

    /** @return array<string, mixed>|null the keys, or null when the code is wrong, used or too old */
    public function exchangeCode(string $code, string $verifier, string $redirectUri, ConnectorAudience $audience): ?array
    {
        $connected = null;
        $keys = DB::transaction(function () use ($code, $verifier, $redirectUri, $audience, &$connected) {
            $grant = ConnectorGrant::where('audience', $audience)->where('code_hash', hash('sha256', $code))->lockForUpdate()->first();
            if (!$grant || $grant->revoked_at) {
                return null;
            }
            if ($grant->code_used_at) {
                $this->revoke($grant); // a code works once: a second use means someone copied it

                return null;
            }

            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if ($grant->code_expires_at->isPast() || !hash_equals($grant->redirect_uri, $redirectUri)
                || !hash_equals($grant->code_challenge, $challenge) || !$this->stillValid($grant)) {
                return null;
            }

            $grant->code_used_at = now();
            $connected = $grant->user;

            return $this->newKeys($grant);
        });
        if ($keys && $connected) {
            $audience === ConnectorAudience::Admin
                ? ConnectorAdminLog::note($connected->id, 'connected')
                : $this->activity->record($connected, 'claude.connected');
        }

        return $keys;
    }

    /** @return array<string, mixed>|null */
    public function refresh(string $refreshToken, ConnectorAudience $audience): ?array
    {
        return DB::transaction(function () use ($refreshToken, $audience) {
            $hash = hash('sha256', $refreshToken);
            $grant = ConnectorGrant::where('audience', $audience)
                ->where(fn ($q) => $q->where('refresh_hash', $hash)->orWhere('previous_refresh_hash', $hash))->lockForUpdate()->first();
            if (!$grant || $grant->revoked_at || !$grant->refresh_expires_at || $grant->refresh_expires_at->isPast() || !$this->stillValid($grant)) {
                return null;
            }
            if ($grant->refresh_hash !== $hash && $grant->refreshed_at->lt(now()->subSeconds(self::RETRY_SECONDS))) {
                $this->revoke($grant);

                return null;
            }

            return $this->newKeys($grant);
        });
    }

    /** The connected dropshipper's grant, or null when the key no longer works. */
    public function resolve(?string $accessToken, ConnectorAudience $audience): ?ConnectorGrant
    {
        if (!$accessToken) {
            return null;
        }
        $grant = ConnectorGrant::with('user')->where('audience', $audience)->where('access_hash', hash('sha256', $accessToken))->first();
        if (!$grant || $grant->revoked_at || $grant->access_expires_at->isPast() || !$this->stillValid($grant)) {
            return null;
        }
        if (!$grant->last_used_at || $grant->last_used_at->lt(now()->subMinutes(5))) {
            $grant->forceFill(['last_used_at' => now()])->save();
        }

        return $grant;
    }

    /** Claude closed the connection from its side. The panel's own button is logged by the panel. */
    public function revokeToken(string $token, ConnectorAudience $audience): void
    {
        $hash = hash('sha256', $token);
        $grant = ConnectorGrant::where('audience', $audience)
            ->where(fn ($q) => $q->where('access_hash', $hash)->orWhere('refresh_hash', $hash))->first();
        if ($grant && !$grant->revoked_at) {
            $this->revoke($grant);
            if ($audience === ConnectorAudience::Admin) {
                ConnectorAdminLog::note($grant->user_id, 'disconnected', 'From Claude');
            } elseif ($grant->user) {
                $this->activity->record($grant->user, 'claude.disconnect', 'Claude থেকে');
            }
        }
    }

    /** Connections that still work for this account (one per Claude app they signed in from). */
    public function activeGrants(User $user, ConnectorAudience $audience): Collection
    {
        return ConnectorGrant::with('user')->where('audience', $audience)->where('user_id', $user->id)->whereNull('revoked_at')->whereNotNull('code_used_at')
            ->where('refresh_expires_at', '>', now())->get()->filter(fn (ConnectorGrant $grant) => $this->stillValid($grant))->values();
    }

    /** Closes every connection of this account, also a sign-in that is only half finished. */
    public function disconnect(User $user, ConnectorAudience $audience): void
    {
        ConnectorGrant::where('audience', $audience)->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    private function revoke(ConnectorGrant $grant): void
    {
        $grant->forceFill(['revoked_at' => now()])->save();
    }

    /** Account still allowed, the password was not changed since connecting, and an admin sign-in is not too old. */
    private function stillValid(ConnectorGrant $grant): bool
    {
        $maxDays = $grant->audience->maxDays();
        if ($maxDays && $grant->code_used_at?->lt(now()->subDays($maxDays))) {
            return false;
        }

        return $grant->audience->mayConnect($grant->user) && hash_equals($grant->password_mark, self::passwordMark($grant->user));
    }

    private static function passwordMark(User $user): string
    {
        return hash('sha256', (string) $user->password);
    }

    private function newKeys(ConnectorGrant $grant): array
    {
        $access = 'rbc_at_' . Str::random(64);
        $refresh = 'rbc_rt_' . Str::random(64);
        $grant->forceFill([
            'access_hash' => hash('sha256', $access),
            'access_expires_at' => now()->addSeconds(self::ACCESS_SECONDS),
            'previous_refresh_hash' => $grant->refresh_hash,
            'refresh_hash' => hash('sha256', $refresh),
            'refreshed_at' => now(),
            'refresh_expires_at' => now()->addDays($grant->audience->idleDays()),
        ])->save();

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_SECONDS,
            'refresh_token' => $refresh,
            'scope' => self::SCOPE,
        ];
    }
}
