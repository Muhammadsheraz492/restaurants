<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Roles;

/**
 * Shift definitions and the weekly roster (the planner). A roster day is one
 * row per employee: either a shift or a day off.
 */
class ShiftController extends Controller
{
    /** A day off planned here becomes a Day off in attendance; a changed day drops it. */
    public function __construct(protected AttendanceService $attendance)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $today = BusinessDayService::today();

        $shifts = Shift::query()
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->withCount(['assignments as upcoming_count' => fn ($q) => $q->whereDate('business_date', '>=', $today)])
            ->with('branch:id,name')
            ->orderBy('starts_at')
            ->get();

        return response()->json(['data' => $shifts->map(fn (Shift $s) => $this->payload($s))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $branchId = $this->requiredBranchId($request);

        $shift = Shift::create($data + [
            'code' => $this->generateCode($data['name'], $branchId),
            'branch_id' => $branchId,
        ]);

        return response()->json([
            'message' => "Shift “{$shift->name}” created.",
            'data' => $this->payload($shift),
        ], 201);
    }

    public function update(Request $request, Shift $shift): JsonResponse
    {
        $shift->update($this->validated($request, $shift));

        return response()->json([
            'message' => "Shift “{$shift->name}” updated.",
            'data' => $this->payload($shift),
        ]);
    }

    /** Hidden, not erased: past roster days and attendance still name it. Future days are cleared. */
    public function destroy(Shift $shift): JsonResponse
    {
        DB::transaction(function () use ($shift) {
            $shift->assignments()->whereDate('business_date', '>=', BusinessDayService::today())->delete();
            $shift->delete();
        });

        return response()->json(['message' => "Shift “{$shift->name}” deleted."]);
    }

    /* ---- Planner --------------------------------------------------------- */

    /** One week (Monday to Sunday) of the roster: who works what, day by day. */
    public function planner(Request $request): JsonResponse
    {
        $request->validate([
            'week_start' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $start = CarbonImmutable::parse($request->query('week_start', BusinessDayService::today()))->startOfWeek();
        $end = $start->endOfWeek();
        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        $employees = $this->employees($branchId);

        $assignments = ShiftAssignment::with(['shift', 'branch:id,name'])
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('business_date', [$start->toDateString(), $end->toDateString()])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        $schedule = [];
        foreach ($assignments as $a) {
            $scheduleKey = $branchId !== null
                ? (string) $a->employee_id
                : $a->employee_id.':'.($a->branch_id ?? 'shared');
            $schedule[$scheduleKey][$a->business_date->toDateString()] = [
                'shift_id' => $a->shift_id,
                'is_day_off' => (bool) $a->is_day_off,
                'notes' => $a->notes,
                'branch_id' => $a->branch_id,
                'branch' => $a->branch?->name,
                'shift' => $a->shift ? $this->payload($a->shift) : null,
            ];
        }

        $shifts = Shift::where('is_active', true)
            ->when($branchId, fn ($q) => $q->where(fn ($s) => $s->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->orderBy('starts_at')
            ->get();

        $branchNames = $request->user()->accessibleBranches()->pluck('name', 'id');
        $employeeRows = $employees->flatMap(function (Employee $employee) use ($branchId, $assignments, $branchNames) {
            if ($branchId !== null) {
                return [[
                    'row_key' => (string) $employee->id,
                    'id' => $employee->id,
                    'name' => $employee->name,
                    'position' => $employee->position,
                    'branch_id' => $branchId,
                    'branch' => $branchNames->get($branchId) ?? $employee->branch?->name,
                ]];
            }

            $employeeAssignments = $assignments->where('employee_id', $employee->id);
            $branchIds = collect([$employee->branch_id])
                ->merge($employee->branches->pluck('id'))
                ->merge($employeeAssignments->pluck('branch_id'))
                ->filter()
                ->unique()
                ->values();

            if ($employeeAssignments->contains(fn (ShiftAssignment $assignment) => $assignment->branch_id === null)) {
                $branchIds->push(null);
            }

            if ($branchIds->isEmpty()) {
                $branchIds = collect([null]);
            }

            return $branchIds->map(fn ($id) => [
                'row_key' => $employee->id.':'.($id ?? 'shared'),
                'id' => $employee->id,
                'name' => $employee->name,
                'position' => $employee->position,
                'branch_id' => $id,
                'branch' => $id !== null ? $branchNames->get($id) : 'Shared',
            ])->all();
        })->values();

        return response()->json([
            'data' => [
                'week_start' => $start->toDateString(),
                'week_end' => $end->toDateString(),
                'days' => collect(range(0, 6))->map(fn (int $i) => $start->addDays($i)->toDateString())->all(),
                'employees' => $employeeRows->all(),
                'shifts' => $shifts->map(fn (Shift $s) => $this->payload($s))->all(),
                'schedule' => (object) $schedule,
                'branches' => $request->user()->accessibleBranches()->map->only(['id', 'name'])->values(),
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    /** Put someone on a shift for a day, or give them the day off. Replaces what was there. */
    public function assign(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)->where('is_active', true)],
            'business_date' => ['required', 'date'],
            'shift_id' => [
                'nullable',
                Rule::exists('shifts', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $branchId = $this->requiredBranchId($request);
        $employee = $this->employees($branchId)->firstWhere('id', (int) $data['employee_id']);
        abort_unless($employee, 404);
        $shift = ! empty($data['shift_id']) ? Shift::whereKey($data['shift_id'])->where('is_active', true)->firstOrFail() : null;
        abort_unless(! $shift || $shift->branch_id === null || (int) $shift->branch_id === $branchId, 422, 'The selected shift belongs to another branch.');

        $assignment = ShiftAssignment::where('employee_id', $employee->id)
            ->whereDate('business_date', $data['business_date'])
            ->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)->orWhereNull('branch_id');
            })
            ->first();

        $assignment ??= new ShiftAssignment;
        $assignment->fill([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'employee_id' => $employee->id,
            'business_date' => $data['business_date'],
                'shift_id' => $data['shift_id'] ?? null,
                // No shift chosen means the day off.
                'is_day_off' => empty($data['shift_id']),
                'notes' => $data['notes'] ?? null,
                'assigned_by' => $request->user()->id,
            ])->save();

        $this->attendance->rosterChanged((int) $employee->id, $assignment->business_date->toDateString(), $branchId);

        return response()->json(['data' => ['id' => $assignment->id]], 201);
    }

    /** Clear a day back to unplanned. */
    public function unassign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'business_date' => ['required', 'date'],
        ]);

        $branchId = $this->requiredBranchId($request);

        ShiftAssignment::where('employee_id', $data['employee_id'])
            ->whereDate('business_date', $data['business_date'])
            ->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)->orWhereNull('branch_id');
            })
            ->delete();

        $this->attendance->rosterChanged((int) $data['employee_id'], CarbonImmutable::parse($data['business_date'])->toDateString(), $branchId);

        return response()->json(['message' => 'Day cleared.']);
    }

    /** Repeat one week's roster on another, overwriting the target days it covers. */
    public function copyWeek(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_week' => ['required', 'date'],
            'target_week' => ['required', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $source = CarbonImmutable::parse($data['source_week'])->startOfWeek();
        $target = CarbonImmutable::parse($data['target_week'])->startOfWeek();
        abort_if($source->equalTo($target), 422, 'Pick a different week to copy into.');

        $branchId = $data['branch_id'] ?? $request->attributes->get('branch_id');
        $branchId = $branchId !== null ? (int) $branchId : null;
        $employeeIds = $this->employees($branchId)->pluck('id');

        $rows = ShiftAssignment::whereIn('employee_id', $employeeIds)
            ->whereBetween('business_date', [$source->toDateString(), $source->endOfWeek()->toDateString()])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        DB::transaction(function () use ($rows, $source, $target, $request, $branchId) {
            foreach ($rows as $row) {
                $date = $target->addDays($source->diffInDays($row->business_date))->toDateString();

                $assignment = ShiftAssignment::where('employee_id', $row->employee_id)
                    ->whereDate('business_date', $date)
                    ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                        $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
                    }))
                    ->first() ?? new ShiftAssignment;
                $assignment->fill([
                    'tenant_id' => $row->tenant_id,
                    'branch_id' => $branchId ?? $row->branch_id,
                    'employee_id' => $row->employee_id,
                    'business_date' => $date,
                        'shift_id' => $row->shift_id,
                        'is_day_off' => $row->is_day_off,
                        'notes' => $row->notes,
                        'assigned_by' => $request->user()->id,
                    ])->save();

                $this->attendance->rosterChanged($row->employee_id, $date, $branchId);
            }
        });

        return response()->json(['message' => "Copied {$rows->count()} day(s) into the week of {$target->format('j M')}."]);
    }

    /* ---- Helpers ---------------------------------------------------------- */

    protected function employees(?int $branchId)
    {
        return Employee::with(['branch:id,name', 'branches:id,name'])
            ->where('is_active', true)
            ->when($branchId, fn ($q, $id) => $q->where(function ($branch) use ($id) {
                $branch->where('employees.branch_id', (int) $id)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $id));
            }))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
    }

    protected function activeBranchId(Request $request): ?int
    {
        $branchId = $request->attributes->get('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    protected function requiredBranchId(Request $request): int
    {
        $branchId = $this->activeBranchId($request);
        abort_unless($branchId, 422, 'Select a specific branch before changing the roster.');

        return $branchId;
    }

    /** @return array{id:int|null,name:string,code:string|null,is_all:bool} */
    protected function branchContext(Request $request): array
    {
        $branch = $request->attributes->get('branch');

        return [
            'id' => $branch?->id,
            'name' => $branch?->name
                ?? ($request->user()->hasRole(Roles::ADMIN) ? 'All branches' : 'All assigned branches'),
            'code' => $branch?->code,
            'is_all' => $branch === null,
        ];
    }

    /**
     * "Morning Shift" → "MS", "Night" → "NIG"; a taken code gets a number,
     * "MS2". Set once on creation and never changed by an edit.
     */
    protected function generateCode(string $name, ?int $branchId = null): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $base = count($words) > 1
            ? implode('', array_map(fn ($w) => $w[0], array_slice($words, 0, 3)))
            : substr($words[0] ?? 'SH', 0, 3);
        $base = strtoupper($base) ?: 'SH';

        // Deleted shifts count too, so an old code never comes back meaning something else.
        $taken = Shift::withTrashed()
            ->where('code', 'like', $base.'%')
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->pluck('code')
            ->all();

        $code = $base;
        for ($n = 2; in_array($code, $taken, true); $n++) {
            $code = $base.$n;
        }

        return $code;
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Shift $shift = null): array
    {
        $branchId = $request->attributes->get('branch_id');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100',
                Rule::unique('shifts', 'name')
                    ->where(fn ($q) => $q->where('tenant_id', $request->user()->tenant_id)->where('branch_id', $branchId))
                    ->ignore($shift?->id)],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'different:starts_at'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_active' => ['boolean'],
        ], [
            'ends_at.different' => 'The shift must end at a different time than it starts.',
            'name.unique' => 'A shift with this name already exists.',
        ]);

        $data['break_minutes'] = (int) ($data['break_minutes'] ?? 0);
        [$sh, $sm] = array_map('intval', explode(':', $data['starts_at']));
        [$eh, $em] = array_map('intval', explode(':', $data['ends_at']));
        $length = (($eh * 60 + $em) - ($sh * 60 + $sm) + 1440) % 1440;
        if ($data['break_minutes'] >= $length) {
            throw ValidationException::withMessages([
                'break_minutes' => sprintf('The break must be shorter than the %dh %02dm shift.', intdiv($length, 60), $length % 60),
            ]);
        }
        $data['color'] = $data['color'] ?? '#3b82f6';

        return $data;
    }

    /** @return array<string, mixed> */
    protected function payload(Shift $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'code' => $s->code,
            'starts_at' => substr((string) $s->starts_at, 0, 5),
            'ends_at' => substr((string) $s->ends_at, 0, 5),
            'break_minutes' => (int) $s->break_minutes,
            'paid_hours' => $s->paidHours(),
            'crosses_midnight' => $s->crossesMidnight(),
            'color' => $s->color ?: '#3b82f6',
            'is_active' => (bool) $s->is_active,
            'branch' => $s->relationLoaded('branch') ? $s->branch?->name : null,
            'upcoming_count' => $s->upcoming_count ?? null,
        ];
    }
}
