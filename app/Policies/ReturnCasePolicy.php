<?php

namespace App\Policies;

use App\Models\MeliAccount;
use App\Models\ReturnCase;
use App\Models\User;

class ReturnCasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin()
            || $user->isOperations()
            || MeliAccount::query()->where('user_id', $user->id)->exists();
    }

    public function view(User $user, ReturnCase $returnCase): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $account = $returnCase->meliAccount;

        return $account !== null && (int) $account->user_id === (int) $user->id;
    }

    public function update(User $user, ReturnCase $returnCase): bool
    {
        return $this->view($user, $returnCase);
    }

    public function createForAccount(User $user, int $meliAccountId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return MeliAccount::query()
            ->where('id', $meliAccountId)
            ->where('user_id', $user->id)
            ->exists();
    }
}
