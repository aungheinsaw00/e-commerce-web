<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MembershipPayment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'user_id', 'payment_method_id', 'payment_method_name', 'transaction_reference',
        'amount_mmk', 'duration_months', 'currency', 'proof_path', 'proof_hash',
        'status', 'reviewed_by', 'reviewed_at', 'review_notes', 'starts_at', 'expires_at',
    ];

    protected $hidden = ['proof_path', 'proof_hash'];

    protected function casts(): array
    {
        return [
            'amount_mmk' => 'integer',
            'duration_months' => 'integer',
            'reviewed_at' => 'datetime',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }
}
