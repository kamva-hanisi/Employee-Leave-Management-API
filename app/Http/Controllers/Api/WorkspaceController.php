<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LeaveRequestResource;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkspaceController extends Controller
{
    public function __construct(private readonly LeaveWorkflow $workflow) {}

    public function overview(Request $request): array
    {
        $user = $request->user();
        $visible = $this->workflow->visibleTo($user);

        return [
            'requests' => (clone $visible)->count(),
            'pending' => (clone $visible)->where('status', 'pending')->count(),
            'approved' => (clone $visible)->where('status', 'approved')->count(),
            'awaiting_review' => $user->role === 'employee' ? null : $this->workflow->approvalQueue($user)->count(),
            'employees' => $user->role === 'hr' ? Employee::query()->whereHas('user', fn ($users) => $users->where('active', true))->count() : null,
            'leave_types' => $user->role === 'hr' ? LeaveType::query()->where('active', true)->count() : null,
            'recent' => LeaveRequestResource::collection($visible->with(['employee.user', 'leaveType'])
                ->latest('id')->limit(5)->get()),
        ];
    }

    public function balances(Request $request): array
    {
        $values = $request->validate(['year' => ['nullable', 'integer', 'between:1900,2200']]);
        $year = $values['year'] ?? now()->year;
        $employee = $request->user()->employee;

        return ['year' => (int) $year, 'data' => $employee ? $this->workflow->balances($employee, (int) $year) : []];
    }

    public function options(Request $request): array
    {
        return ['leave_types' => LeaveType::query()
            ->when($request->user()->role !== 'hr', fn ($query) => $query->where('active', true))
            ->orderBy('name')->get(['id', 'name', 'active'])];
    }

    public function calendar(Request $request): array
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        abort_if(CarbonImmutable::parse($dates['from'])->diffInDays(CarbonImmutable::parse($dates['to'])) >= 366, 422,
            'Choose a calendar range of 366 days or less.');

        $user = $request->user();
        $employee = $user->employee;
        $leaves = LeaveRequest::query()->with('employee.user')->where('status', 'approved')
            ->whereDate('start_date', '<=', $dates['to'])->whereDate('end_date', '>=', $dates['from'])
            ->when($user->role !== 'hr', fn (Builder $query) => $query->whereHas('employee',
                fn (Builder $employees) => $employees->where('department', $employee?->department)
                    ->when($user->role === 'manager' && $employee !== null, fn (Builder $team) => $team->orWhere('manager_id', $employee->id))))
            ->orderBy('start_date')->get();

        return [
            'data' => $leaves->map(fn (LeaveRequest $leave) => [
                'id' => $leave->id,
                'employee' => $leave->employee->user->name,
                'department' => $leave->employee->department,
                'start_date' => $leave->start_date->toDateString(),
                'end_date' => $leave->end_date->toDateString(),
            ]),
            'holidays' => DB::table('leave_holidays')->whereBetween('date', [$dates['from'], $dates['to']])->orderBy('date')->get(),
        ];
    }

    public function notifications(Request $request): array
    {
        $notifications = $request->user()->notifications();

        return [
            'unread' => $request->user()->unreadNotifications()->count(),
            'data' => $notifications->limit(50)->get(['id', 'data', 'read_at', 'created_at']),
        ];
    }

    public function readNotifications(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->noContent();
    }
}
