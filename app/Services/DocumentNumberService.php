<?php

namespace App\Services;

use App\Models\Scopes\BranchScope;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Per-tenant sequential document numbers (PO-000001, GRN-000001, ...). The
 * lookup runs through the model's tenant global scope, so every tenant gets its
 * own sequence.
 *
 * A number is "highest so far, plus one", which two people saving at the same
 * moment would both compute. Callers therefore save the document inside
 * locked(): a per-tenant cache lock held until the row carrying the number is
 * committed, so the next caller reads it. Some tables also have a unique
 * (tenant_id, number) index; the lock keeps that from ever firing.
 */
class DocumentNumberService
{
    public const PAD = 6;

    public function __construct(protected TenantContext $tenant)
    {
    }
    public function locked(string $kind, callable $callback): mixed
    {
        $tenantId = $this->tenant->id() ?? 'none';

        return Cache::lock('document-number:'.$tenantId.':'.$kind, 15)->block(5, $callback);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function next(string $modelClass, string $prefix): string
    {
        $query = $modelClass::query();
        if (in_array('branch_id', $query->getModel()->getFillable(), true)) {
            $query->withoutGlobalScope(BranchScope::class);
        }

        $seq = 0;
        foreach ($query->whereNotNull('number')->pluck('number') as $number) {
            if (preg_match('/(\d+)\s*$/', (string) $number, $m)) {
                $seq = max($seq, (int) $m[1]);
            }
        }

        do {
            $candidate = $prefix.str_pad((string) (++$seq), self::PAD, '0', STR_PAD_LEFT);
        } while ($query->where('number', $candidate)->exists());

        return $candidate;
    }
}