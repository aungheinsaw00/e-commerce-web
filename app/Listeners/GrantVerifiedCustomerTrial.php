<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\FreeTrialService;
use Illuminate\Auth\Events\Verified;

class GrantVerifiedCustomerTrial
{
    public function __construct(private readonly FreeTrialService $trials) {}

    public function handle(Verified $event): void
    {
        if ($event->user instanceof User) {
            $this->trials->grant($event->user);
        }
    }
}
