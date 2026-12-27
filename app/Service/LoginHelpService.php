<?php

namespace App\Service;

use App\Models\LoginError;
use App\Models\PasswordChangeLog;
use App\Models\User;
use App\Models\WaTemplateSend;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Support → Login Help: people who typed a wrong password and have not signed in since.
 *
 * Nothing is stored for this list. It is worked out from login_errors and login_success_logs,
 * so a person leaves it by themselves the moment they sign in.
 */
class LoginHelpService
{
    public const MESSAGE = 'Incorrect password';

    /** An admin opening someone's account is not that person signing in. */
    private const ADMIN_LOGIN_TYPES = ['login_as_vendor', 'login_as_dropshipper'];

    private const STAFF = ['admin', 'superadmin', 'product manager'];

    /** @return Collection<int, array> newest failed login first */
    public function waiting(int $days): Collection
    {
        $failed = LoginError::query()
            ->selectRaw('user_id, COUNT(*) as attempts, MIN(created_at) as first_at, MAX(created_at) as last_at')
            ->where('message', self::MESSAGE)
            ->whereNotNull('user_id')
            ->where('created_at', '>=', now()->subDays($days))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('login_success_logs as s')
                ->whereColumn('s.user_id', 'login_errors.user_id')
                ->whereNotIn('s.login_type', self::ADMIN_LOGIN_TYPES)
                ->whereColumn('s.logged_in_at', '>=', 'login_errors.created_at'))
            ->groupBy('user_id')
            ->toBase()->get()->keyBy('user_id');

        $users = User::whereIn('id', $failed->keys())
            ->get(['id', 'name', 'email', 'phone', 'user_type', 'role', 'banned'])
            ->reject(fn (User $u) => array_intersect(
                [strtolower((string) $u->user_type), strtolower((string) $u->role)], self::STAFF
            ));

        $samePhoneLogins = $this->lastLoginByPhone($users);
        $messages = $this->lastMessages($users->pluck('id'), $days);
        $resets = $this->lastResets($users->pluck('id'), $days);

        return $users
            // One phone can have several accounts and a wrong password is logged on the oldest one:
            // signing in to another account on that phone means the person got in.
            ->reject(fn (User $u) => ($samePhoneLogins[$this->localPhone($u->phone)] ?? '') >= $failed[$u->id]->last_at)
            ->map(function (User $u) use ($failed, $messages, $resets) {
                $row = $failed[$u->id];
                $message = $messages[$u->id] ?? null;
                $reset = $resets[$u->id] ?? null;

                return [
                    'user_id' => $u->id,
                    'name' => $u->name,
                    'phone' => $u->phone,
                    'email' => $u->email,
                    'user_type' => $u->user_type,
                    'is_active' => (int) $u->banned !== 1,
                    'attempts' => (int) $row->attempts,
                    'first_failed_at' => $this->iso($row->first_at),
                    'last_failed_at' => $this->iso($row->last_at),
                    // Only what happened after this trouble began counts as help for it.
                    'messaged_at' => $message && $message->at >= $row->first_at ? $this->iso($message->at) : null,
                    'messaged_by' => $message && $message->at >= $row->first_at ? $message->by_name : null,
                    'password_reset_at' => $reset && $reset->at >= $row->first_at ? $this->iso($reset->at) : null,
                ];
            })
            ->sortByDesc('last_failed_at')
            ->values();
    }

    /** @return array<string, string> local phone => last sign-in on any account with that phone */
    private function lastLoginByPhone(Collection $users): array
    {
        $variants = $users->map(fn (User $u) => $this->localPhone($u->phone))->filter()->unique()
            ->flatMap(fn ($p) => [$p, "0{$p}", "88{$p}", "880{$p}", "+88{$p}", "+880{$p}"]);

        $last = [];
        foreach ($variants->chunk(900) as $chunk) {
            $rows = DB::table('users as u')
                ->join('login_success_logs as s', 's.user_id', '=', 'u.id')
                ->whereIn('u.phone', $chunk->values())
                ->whereNotIn('s.login_type', self::ADMIN_LOGIN_TYPES)
                ->groupBy('u.phone')
                ->selectRaw('u.phone, MAX(s.logged_in_at) as at')->get();
            foreach ($rows as $row) {
                $key = $this->localPhone($row->phone);
                $last[$key] = max($last[$key] ?? '', (string) $row->at);
            }
        }

        return $last;
    }

    private function lastMessages(Collection $userIds, int $days): Collection
    {
        return WaTemplateSend::query()
            ->leftJoin('users as a', 'a.id', '=', 'wa_template_sends.sent_by')
            ->where('target_type', 'user')
            ->whereIn('target_id', $userIds)
            ->where('wa_template_sends.created_at', '>=', now()->subDays($days))
            ->orderBy('wa_template_sends.id')
            ->selectRaw('target_id, wa_template_sends.created_at as at, a.name as by_name')
            ->toBase()->get()->keyBy('target_id'); // the last one wins
    }

    private function lastResets(Collection $userIds, int $days): Collection
    {
        return PasswordChangeLog::query()
            ->whereIn('user_id', $userIds)
            ->where('created_at', '>=', now()->subDays($days))
            ->groupBy('user_id')
            ->selectRaw('user_id, MAX(created_at) as at')
            ->toBase()->get()->keyBy('user_id');
    }

    /** 01712345678, +8801712345678 ... -> 1712345678 */
    private function localPhone(?string $phone): string
    {
        return preg_replace('/^(88)?0?/', '', preg_replace('/\D+/', '', (string) $phone));
    }

    private function iso(string $utc): string
    {
        return \Carbon\Carbon::parse($utc, 'UTC')->toIso8601ZuluString();
    }
}
