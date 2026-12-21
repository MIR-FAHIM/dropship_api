<?php

namespace App\Service;

use App\Models\AppSetting;
use App\Models\MarketerProfile;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;

/**
 * Admin switches that let new marketers, dropshippers and suppliers sign in without waiting
 * for an admin. Each role has its own switch (Admin → Settings → Auto approval).
 *
 * Only accounts that registered and were never reviewed (users.awaiting_approval) are approved,
 * at registration or, if the switch was turned on later, at their next sign-in.
 * An account an admin deactivated, or a rejected partner application, is never reopened.
 */
class AutoApprovalService
{
    public const ROLES = ['marketer', 'dropshipper', 'supplier'];

    public static function key(string $role): string
    {
        return "auto_approve_{$role}";
    }

    /** @return array{marketer:bool, dropshipper:bool, supplier:bool} */
    public function settings(): array
    {
        return collect(self::ROLES)->mapWithKeys(fn ($r) => [$r => $this->enabled($r)])->all();
    }

    public function enabled(string $role): bool
    {
        return in_array($role, self::ROLES, true) && AppSetting::getBool(self::key($role));
    }

    public function update(array $values, ?int $adminId): array
    {
        foreach (self::ROLES as $role) {
            if (array_key_exists($role, $values)) {
                AppSetting::setValue(self::key($role), $values[$role] ? '1' : '0', $adminId);
            }
        }

        return $this->settings();
    }

    /** marketer | dropshipper | supplier | null */
    public static function roleOf(User $user): ?string
    {
        return match ($user->user_type) {
            'marketer' => 'marketer',
            'dropshipper' => 'dropshipper',
            'vendor' => 'supplier',
            default => null,
        };
    }

    /**
     * Right after sign-up: approve now if the role's switch is on, otherwise mark the account
     * as waiting for review. Returns true when the account is active.
     */
    public function handleNewAccount(User $user): bool
    {
        $role = self::roleOf($user);
        if ($role && $this->enabled($role)) {
            $this->approve($user, $role);

            return true;
        }

        $user->forceFill(['awaiting_approval' => true])->save();

        return false;
    }

    /** At sign-in: approves a never-reviewed account if its role's switch is on now. */
    public function approveAtLogin(User $user): bool
    {
        $role = self::roleOf($user);
        if (! $user->banned || ! $user->awaiting_approval || ! $role || ! $this->enabled($role) || $user->account_closed_at) {
            return false;
        }
        if ($role === 'marketer') {
            $status = MarketerProfile::where('user_id', $user->id)->value('application_status');
            if ($status !== MarketerProfile::STATUS_PENDING) {
                return false; // rejected or suspended partners stay out
            }
        }

        $this->approve($user, $role);

        return true;
    }

    private function approve(User $user, string $role): void
    {
        DB::transaction(function () use ($user, $role) {
            if ($role === 'marketer') {
                MarketerProfile::where('user_id', $user->id)->update([
                    'application_status' => MarketerProfile::STATUS_APPROVED,
                    'rejection_reason' => null,
                    'reviewed_by' => null, // null reviewer = approved automatically
                    'reviewed_at' => now(),
                ]);
            }
            if ($role === 'supplier') {
                Vendor::where('user_id', $user->id)->update(['is_active' => true]);
            }
            $user->forceFill(['banned' => 0, 'awaiting_approval' => false])->save();
        });
    }
}
