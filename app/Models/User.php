<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'phone_num', 'address', 'role', 'is_active',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'membership_expires_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function hasActiveMembership(): bool
    {
        return $this->is_active && $this->membership_expires_at?->isFuture() === true;
    }

    public function canViewCatalogDetails(): bool
    {
        return $this->is_active && ($this->isAdmin() || $this->hasActiveMembership());
    }

    public function membershipPayments()
    {
        return $this->hasMany(MembershipPayment::class)->latest('id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function cart()
    {
        return $this->hasOne(Cart::class);
    }

    public function spending()
    {
        return $this->hasOne(UserSpending::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class)->orderByDesc('created_at');
    }

    public function refundRequests()
    {
        return $this->hasMany(RefundRequest::class);
    }
}
