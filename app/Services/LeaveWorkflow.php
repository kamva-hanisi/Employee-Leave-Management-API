<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Notifications\LeaveActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveWorkflow
{
    public const DEFAULT_WORKDAYS = [1, 2, 3, 4, 5];
    public const RESERVED_STATUSES = ['pending', 'approved'];

    public function visibleTo(User $user): Builder
    {
        $query = LeaveRequest::query();
        if ($user->role === 'hr') {
            return $query;
        }

        $employeeId = $user->employee?->id;
        return $query->whereHas('employee', function (Builder $employees) use ($user, $employeeId) {
            $employees->whereKey($employeeId);
            if ($user->role === 'manager' && $employeeId !== null) {
                $employees->orWhere('manager_id', $employeeId);
            }
        });
    }

    public function approvalQueue(User $user): Builder
    {
        return $this->visibleTo($user)
            ->where('status', 'pending')
            ->where('employee_id', '!=', $user->employee?->id ?? 0);
    }

    public function canReview(User $user, Employee $employee): bool
    {
        return $employee->user_id !== $user->id
            && ($user->role === 'hr'
                || ($user->role === 'manager' && $user->employee !== null && $user->employee->id === $employee->manager_id));
    }

    public function daysByYear(Employee $employee, string $start, string $end, bool $legacy = false): array
    {
        $holidays = $legacy ? [] : DB::table('leave_holidays')->whereBetween('date', [$start, $end])
            ->pluck('date')->flip()->all();
        $workdays = $legacy ? self::DEFAULT_WORKDAYS : ($employee->workdays ?? self::DEFAULT_WORKDAYS);
        $days = [];
        $last = CarbonImmutable::parse($end);

        for ($date = CarbonImmutable::parse($start); $date <= $last; $date = $date->addDay()) {
            if (in_array($date->dayOfWeekIso, $workdays, true) && ! isset($holidays[$date->toDateString()])) {
                $days[$date->year] = ($days[$date->year] ?? 0) + 1;
            }
        }

        return $days;
    }

    public function chargedDays(LeaveRequest $leave): array
    {
        return $leave->days_by_year ?? $this->daysByYear(
            $leave->employee,
            $leave->start_date->toDateString(),
            $leave->end_date->toDateString(),
            legacy: true,
        );
    }

    public function balances(Employee $employee, int $year, ?int $excluding = null): Collection
    {
        $usage = [];
        $leaves = LeaveRequest::query()->with('employee')
            ->where('employee_id', $employee->id)
            ->whereIn('status', self::RESERVED_STATUSES)
            ->whereDate('start_date', '<=', "$year-12-31")
            ->whereDate('end_date', '>=', "$year-01-01")
            ->when($excluding !== null, fn (Builder $query) => $query->whereKeyNot($excluding))
            ->get();

        foreach ($leaves as $leave) {
            $type = $leave->leave_type_id;
            $status = $leave->status;
            $usage[$type][$status] = ($usage[$type][$status] ?? 0) + ($this->chargedDays($leave)[$year] ?? 0);
        }

        return LeaveType::query()->orderBy('name')->get()->map(function (LeaveType $type) use ($usage) {
            $approved = $usage[$type->id]['approved'] ?? 0;
            $pending = $usage[$type->id]['pending'] ?? 0;

            return [
                'id' => $type->id,
                'name' => $type->name,
                'active' => $type->active,
                'allowance' => $type->annual_days,
                'approved' => $approved,
                'pending' => $pending,
                'available' => $type->annual_days === null ? null : $type->annual_days - $approved - $pending,
            ];
        });
    }

    public function checkAllowance(Employee $employee, int $type, array $days, ?int $excluding = null): void
    {
        foreach ($days as $year => $count) {
            $available = $this->balances($employee, (int) $year, $excluding)->firstWhere('id', $type)['available'];
            if ($available !== null && $available < $count) {
                throw ValidationException::withMessages(['leave_type_id' => "Insufficient leave balance for $year."]);
            }
        }
    }

    public function record(LeaveRequest $leave, User $actor, string $action, ?string $note = null): void
    {
        $leave->events()->create(['user_id' => $actor->id, 'action' => $action, 'note' => $note, 'created_at' => now()]);

        $employee = $leave->employee()->with(['user', 'manager.user'])->firstOrFail();
        $reviewers = collect([$employee->manager?->user])->filter(
            fn (?User $user) => $user?->active && in_array($user->role, ['manager', 'hr'], true)
        );
        if ($reviewers->isEmpty()) {
            $reviewers = User::query()->where('role', 'hr')->where('active', true)->get();
        }

        $recipients = match ($action) {
            'submitted', 'updated' => $reviewers,
            'withdrawn', 'cancelled' => $reviewers->push($employee->user),
            default => collect([$employee->user]),
        };

        foreach ($recipients->filter()->unique('id') as $recipient) {
            if ($recipient->active && $recipient->id !== $actor->id) {
                $recipient->notify(new LeaveActivity($leave->id, $employee->user->name, $action));
            }
        }
    }
}
