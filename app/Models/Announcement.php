<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    public const AUDIENCES = [
        'all' => 'Everyone',
        'guests' => 'Guests only',
        'customers' => 'Signed-in customers',
        'active_members' => 'Active members (trial or paid)',
        'trial_members' => 'Current trial members',
        'paid_members' => 'Current paid members',
    ];

    protected $fillable = ['title', 'description', 'audience', 'starts_at', 'expires_at', 'is_active', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'expires_at' => 'datetime', 'is_active' => 'boolean'];
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        $audiences = ['all'];
        if (! $user) {
            $audiences[] = 'guests';
        } elseif (! $user->isAdmin() && $user->is_active) {
            $audiences[] = 'customers';
            if ($user->hasActiveMembership()) {
                $audiences[] = 'active_members';
            }
            if ($user->isOnTrial()) {
                $audiences[] = 'trial_members';
            }
            if ($user->membership_expires_at?->isFuture()) {
                $audiences[] = 'paid_members';
            }
        }
        $now = now();

        return $query->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->whereIn('audience', $audiences)
            ->orderByDesc('starts_at')->orderByDesc('id');
    }
}
