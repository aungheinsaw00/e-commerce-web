<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FreeTrialService
{
    public const DAYS = 30;

    public function grant(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $member = User::lockForUpdate()->findOrFail($user->id);
            if (! $member->trial_eligible || $member->trial_started_at || ! $member->is_active
                || $member->isAdmin() || ! $member->hasVerifiedEmail()) {
                return false;
            }
            $startsAt = now();
            $expiresAt = $startsAt->copy()->addDays(self::DAYS);
            // The persistent digest prevents deletion/re-registration with the same email claiming again.
            $digest = hash('sha256', Str::lower(trim($member->email)));
            $claimed = DB::table('membership_trial_claims')->insertOrIgnore([
                'email_digest' => $digest, 'user_id' => $member->id,
                'claimed_at' => $startsAt, 'expires_at' => $expiresAt,
            ]);
            if (! $claimed) {
                $member->forceFill(['trial_eligible' => false])->save();
                $user->setRawAttributes($member->getAttributes(), true);

                return false;
            }
            $member->forceFill([
                'trial_eligible' => false,
                'trial_started_at' => $startsAt,
                'trial_expires_at' => $expiresAt,
            ])->save();
            $user->setRawAttributes($member->getAttributes(), true);

            return true;
        });
    }
}
