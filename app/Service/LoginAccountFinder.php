<?php

namespace App\Service;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** Which account an email or phone number and password belong to (website login and the Claude connector). */
class LoginAccountFinder
{
    /** The caller must still check the password: without a match this returns the first account found. */
    public static function find(?string $email, ?string $phone, string $password, ?string $type = null): ?User
    {
        if (!empty($email)) {
            return User::where('email', $email)->first();
        }
        if (empty($phone)) {
            return null;
        }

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

        // Phone numbers are not unique: use the account this password belongs to. If it fits
        // several, take an active one, then the type this login page is for, then the oldest.
        $accounts = User::whereIn('phone', $variants)->orderBy('id')->limit(10)->get();

        return $accounts
            ->filter(fn (User $u) => Hash::check($password, $u->password))
            ->sortBy([
                fn (User $a, User $b) => (int) $a->banned <=> (int) $b->banned,
                fn (User $a, User $b) => ($b->user_type === $type) <=> ($a->user_type === $type),
                fn (User $a, User $b) => $a->id <=> $b->id,
            ])
            ->first() ?? $accounts->first();
    }
}
