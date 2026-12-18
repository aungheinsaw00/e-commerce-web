<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewDetails(User $user, Product $product): bool
    {
        return $user->canViewCatalogDetails()
            && ($user->isAdmin() || ($product->is_active && ! $product->trashed()));
    }

    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->isAdmin();
    }

    public function update(User $user, Product $product): bool
    {
        return $user->is_active && $user->isAdmin();
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->is_active && $user->isAdmin();
    }
}
