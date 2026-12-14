<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\PosSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchContextController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();

        if ($data['branch_id'] === null) {
            if (! $user->canViewAllBranches() || ! $user->setCurrentBranch(null)) {
                $message = 'You do not have access to all branches.';

                return response()->json([
                    'message' => $message,
                    'toast' => ['type' => 'error', 'message' => $message],
                ], 403);
            }

            return response()->json([
                'message' => 'Viewing all assigned branches.',
                'toast' => ['type' => 'success', 'message' => 'Viewing all assigned branches.'],
                'data' => [
                    'branch_id' => null,
                    'branch' => null,
                    'pos' => app(PosSettingsService::class)->forTenant($user->tenant_id),
                ],
            ]);
        }

        $branch = Branch::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->whereKey((int) $data['branch_id'])
            ->where('is_active', true)
            ->first();

        if (! $branch || ! $user->canAccessBranch($branch)) {
            $message = 'You do not have access to this branch.';

            return response()->json([
                'message' => $message,
                'toast' => ['type' => 'error', 'message' => $message],
            ], 403);
        }

        if (! $user->setCurrentBranch($branch)) {
            $message = 'You do not have access to this branch.';

            return response()->json([
                'message' => $message,
                'toast' => ['type' => 'error', 'message' => $message],
            ], 403);
        }

        return response()->json([
            'message' => 'Branch switched successfully.',
            'toast' => ['type' => 'success', 'message' => 'Branch switched successfully.'],
            'data' => [
                'branch_id' => $branch->id,
                'branch' => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                ],
                'pos' => app(PosSettingsService::class)->forTenant($user->tenant_id, $branch->id),
            ],
        ]);
    }
}
