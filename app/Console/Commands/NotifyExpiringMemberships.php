<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class NotifyExpiringMemberships extends Command
{
    protected $signature = 'memberships:notify-expiring';

    protected $description = 'Send deduplicated in-app trial and paid-membership expiry reminders';

    public function handle(NotificationService $notifications): int
    {
        $sent = 0;
        User::where('role', '!=', 'admin')->where('is_active', true)
            ->where(fn ($q) => $q->whereNotNull('membership_expires_at')->orWhereNotNull('trial_expires_at'))
            ->chunkById(200, function ($users) use ($notifications, &$sent) {
                foreach ($users as $user) {
                    $created = DB::transaction(function () use ($user, $notifications) {
                        $member = User::lockForUpdate()->find($user->id);
                        if (! $member || ! $member->is_active || $member->isAdmin()) {
                            return false;
                        }
                        $expiry = $member->membershipAccessExpiresAt();
                        if (! $expiry || $expiry->gt(now()->addDays(7))) {
                            return false;
                        }
                        $stage = $expiry->lte(now()) ? 'expired' : ($expiry->lte(now()->addDay()) ? 'one_day' : 'seven_days');
                        $inserted = DB::table('membership_expiry_notices')->insertOrIgnore([
                            'user_id' => $member->id, 'access_expires_at' => $expiry,
                            'stage' => $stage, 'notified_at' => now(),
                        ]);
                        if (! $inserted) {
                            return false;
                        }
                        $expired = $stage === 'expired';
                        $notifications->createForUser(
                            $member,
                            $expired ? 'MEMBERSHIP_EXPIRED' : 'MEMBERSHIP_EXPIRING',
                            $expired ? 'Your membership access has expired' : 'Your membership access expires soon',
                            ($expired ? 'Your membership access ended on ' : 'Your membership access ends on ')
                                .$expiry->format('d M Y, H:i').' '.config('app.timezone').'. Renew for 5,000 MMK for six months; an admin verifies your payment.',
                            ['route' => route('membership.show'), 'expires_at' => $expiry->toIso8601String(), 'stage' => $stage],
                        );

                        return true;
                    });
                    if ($created) {
                        $sent++;
                    }
                }
            });
        $this->info('Membership expiry notifications sent: '.$sent);

        return self::SUCCESS;
    }
}
