<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Validate the active branch before tenant API work is executed. */
class EnsureBranchContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->error('You must be signed in to select a branch.', 401);
        }

        // A user with a closed legacy branch must still be able to call the
        // switch endpoint and recover their session.
        if ($request->is('api/v1/me/branch')) {
            return $next($request);
        }

        $branch = $user->ensureCurrentBranch();

        if (! $branch && ! $user->canViewAllBranches()) {
            return $this->error('Your active branch is unavailable. Please select another branch.', 422);
        }

        $requestedBranchId = $request->input('branch_id');

        if ($request->has('branch_id') && $requestedBranchId !== null) {
            if (! $user->canAccessBranch((int) $requestedBranchId)) {
                return $this->error('You do not have access to the selected branch.', 403);
            }

            if (! $branch || (int) $requestedBranchId !== (int) $branch->id) {
                if ($branch) {
                return $this->error('Switch to the selected branch before continuing.', 422);
                }
            }
        }

        // Reads are safe in the all-branches context. Mutations need one
        // concrete branch because most create/update services use branch_id.
        $isBranchAdministration = $request->is('api/v1/settings/branches')
            || $request->is('api/v1/settings/branches/*');
        $isSharedSupplierMaster = $request->is('api/v1/purchasing/suppliers')
            || $request->is('api/v1/purchasing/suppliers/*');
        if (! $branch
            && ! $isBranchAdministration
            && ! $isSharedSupplierMaster
            && ! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $this->error('Select a specific branch before creating or updating records.', 422);
        }

        $request->attributes->set('branch', $branch);
        $request->attributes->set('branch_id', $branch?->id);

        return $next($request);
    }

    protected function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'toast' => ['type' => 'error', 'message' => $message],
        ], $status);
    }
}