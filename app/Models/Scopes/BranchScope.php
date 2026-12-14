<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Limit branch-owned tenant models to the authenticated user's branch. */
class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        $column = $model->getTable().'.branch_id';

        if (method_exists($user, 'branchIdsForCurrentContext')) {
            $branchIds = $user->branchIdsForCurrentContext();

            // An admin's all-tenant context is intentionally unfiltered.
            if ($branchIds === null) {
                return;
            }
        } else {
            $branchIds = collect([(int) ($user->current_branch_id ?? $user->branch_id)])->filter();
        }

        if ($branchIds->isEmpty()) {
            $builder->whereRaw('1 = 0');

            return;
        }

        if ($model instanceof \App\Models\Employee || $model instanceof \App\Models\Customer) {
            $builder->where(function (Builder $query) use ($column, $branchIds): void {
                $query->whereIn($column, $branchIds)
                    ->orWhereHas('branches', fn ($branches) => $branches->whereIn('branches.id', $branchIds->all()))
                    ->orWhereNull($column);
            });

            return;
        }

        // Null is the existing shared/legacy convention. It remains visible
        // until the later branch backfill assigns historical rows.
        $builder->where(function (Builder $query) use ($column, $branchIds): void {
            $query->whereIn($column, $branchIds)->orWhereNull($column);
        });
    }
}
