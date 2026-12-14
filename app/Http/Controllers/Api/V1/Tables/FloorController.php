<?php

namespace App\Http\Controllers\Api\V1\Tables;

use App\Http\Controllers\Controller;
use App\Models\Floor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Floor plans (req Phase 7): Ground, Terrace, Hall B. */
class FloorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Floor::with(['branch'])->withCount('tables')->orderBy('sort_order')->orderBy('name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        return response()->json([
            'data' => $query->get()->map(fn (Floor $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'sort_order' => (int) $f->sort_order,
                'is_active' => (bool) $f->is_active,
                'tables_count' => (int) $f->tables_count,
                'branch_id' => $f->branch_id,
                'branch' => $f->branch?->name ?? 'Shared',
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $branchId = $this->activeBranchId($request);
        $data = $this->validated($request, $branchId);
        $floor = Floor::create($data + ['branch_id' => $branchId]);

        return response()->json(['data' => [
            'id' => $floor->id,
            'name' => $floor->name,
            'branch_id' => $floor->branch_id,
        ]], 201);
    }

    public function update(Request $request, Floor $floor): JsonResponse
    {
        $floor->update($this->validated($request, $this->activeBranchId($request), $floor));

        return response()->json(['data' => [
            'id' => $floor->id,
            'name' => $floor->name,
            'branch_id' => $floor->branch_id,
        ]]);
    }

    public function destroy(Floor $floor): JsonResponse
    {
        // Tables cascade with the floor, so refuse while any still exist rather
        // than silently deleting a laid-out plan.
        abort_if($floor->tables()->exists(), 422, 'Move or delete this floor\'s tables first.');

        $floor->delete();

        return response()->json(['message' => 'Floor deleted.']);
    }

    protected function validated(Request $request, ?int $branchId, ?Floor $floor = null): array
    {
        // One floor per name in a branch: the floor plan, the POS table picker
        // and the floors list all show floors by name alone. The database
        // compares names without regard to case, so "ground floor" is caught.
        $unique = Rule::unique('floors', 'name')
            ->where('tenant_id', $request->user()->tenant_id)
            ->where(fn ($q) => $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId))
            ->ignore($floor?->id);

        return $request->validate([
            'name' => ['required', 'string', 'max:255', $unique],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:99999'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => 'A floor with this name already exists.',
        ]);
    }

    protected function activeBranchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');

        abort_unless($branchId !== null, 422, 'Select a specific branch before creating or updating floors.');

        return (int) $branchId;
    }
}
