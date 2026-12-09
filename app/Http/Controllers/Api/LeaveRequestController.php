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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    private const RELATIONS = ['employee.user', 'leaveType', 'events.user'];
    private const STATUSES = ['pending', 'approved', 'rejected', 'withdrawn', 'cancelled'];

    public function __construct(private readonly LeaveWorkflow $workflow) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        abort_if(($filters['scope'] ?? null) === 'approvals' && $request->user()->role === 'employee', 403);

        $query = ($filters['scope'] ?? null) === 'approvals'
            ? $this->workflow->approvalQueue($request->user())
            : $this->workflow->visibleTo($request->user());

        if (($filters['scope'] ?? null) === 'mine') {
            $query->where('employee_id', $request->user()->employee?->id);
        }

        return LeaveRequestResource::collection($this->applyFilters($query, $filters)
            ->with(['employee.user', 'leaveType'])->latest('id')->paginate($filters['per_page'] ?? 10));
    }

    public function show(Request $request, LeaveRequest $leaveRequest): LeaveRequestResource
    {
        abort_unless($this->workflow->visibleTo($request->user())->whereKey($leaveRequest->id)->exists(), 403);

        return new LeaveRequestResource($leaveRequest->load(self::RELATIONS));
    }

    public function store(Request $request): LeaveRequestResource
    {
        return $this->save($request);
    }

    public function update(Request $request, LeaveRequest $leaveRequest): LeaveRequestResource
    {
        return $this->save($request, $leaveRequest);
    }

    public function preview(Request $request)
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403);
        $dates = $request->validate($this->dateRules());
        $this->checkDateRange($dates);

        return ['days' => array_sum($this->workflow->daysByYear($employee, $dates['start_date'], $dates['end_date']))];
    }

    private function save(Request $request, ?LeaveRequest $leave = null): LeaveRequestResource
    {
        $actor = $request->user();
        $employeeId = $actor->employee?->id;
        abort_if($employeeId === null || ($leave !== null && $leave->employee_id !== $employeeId), 403);

        $rules = [
            ...$this->dateRules(),
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'reason' => ['required', 'string', 'max:2000'],
            'employee_id' => ['sometimes', 'integer', Rule::in([$employeeId])],
        ];
        $saved = DB::transaction(function () use ($actor, $employeeId, $leave, $request, $rules) {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $current = $leave ? LeaveRequest::query()->lockForUpdate()->findOrFail($leave->id) : null;
            abort_if($current && $current->status !== 'pending', 409, 'Only pending requests can be edited.');

            $existing = $current ? [
                'start_date' => $current->start_date->toDateString(),
                'end_date' => $current->end_date->toDateString(),
                'leave_type_id' => $current->leave_type_id,
                'reason' => $current->reason,
            ] : [];
            $values = Validator::make(array_replace($existing, $request->only(array_keys($rules))), $rules)->validate();
            unset($values['employee_id']);
            $this->checkDateRange($values);

            $type = LeaveType::query()->lockForUpdate()->findOrFail($values['leave_type_id']);
            if (! $type->active) {
                throw ValidationException::withMessages(['leave_type_id' => 'Choose an active leave type.']);
            }

            $days = $this->workflow->daysByYear($employee, $values['start_date'], $values['end_date']);
            if ($days === []) {
                throw ValidationException::withMessages(['start_date' => 'The request must include a working day.']);
            }

            $overlap = $employee->leaveRequests()->whereIn('status', LeaveWorkflow::RESERVED_STATUSES)
                ->whereDate('start_date', '<=', $values['end_date'])->whereDate('end_date', '>=', $values['start_date'])
                ->when($current, fn ($query) => $query->whereKeyNot($current->id))->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['start_date' => 'The dates overlap an existing leave request.']);
            }

            $this->workflow->checkAllowance($employee, $type->id, $days, $current?->id);
            $record = $current ?? new LeaveRequest(['employee_id' => $employeeId, 'status' => 'pending']);
            $record->fill([...$values, 'days_by_year' => $days])->save();
            $this->workflow->record($record, $actor, $current ? 'updated' : 'submitted');

            return $record;
        }, 3);

        return new LeaveRequestResource($saved->load(self::RELATIONS));
    }

    public function updateStatus(Request $request, LeaveRequest $leaveRequest): LeaveRequestResource
    {
        $values = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected', 'withdrawn', 'cancelled'])],
            'note' => ['required_if:status,rejected,cancelled', 'nullable', 'string', 'max:2000'],
        ]);
        $actor = $request->user();
        $status = $values['status'];

        $saved = DB::transaction(function () use ($actor, $leaveRequest, $status, $values) {
            $employee = Employee::query()->lockForUpdate()->findOrFail($leaveRequest->employee_id);
            $leave = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_unless($status === 'withdrawn'
                ? $employee->user_id === $actor->id
                : $this->workflow->canReview($actor, $employee), 403);

            $expected = $status === 'cancelled' ? 'approved' : 'pending';
            abort_unless($leave->status === $expected, 409, "This action requires a $expected request.");

            if ($status === 'approved') {
                abort_unless($employee->user()->where('active', true)->exists(), 409, 'This employee is archived.');
                LeaveType::query()->lockForUpdate()->findOrFail($leave->leave_type_id);
                $this->workflow->checkAllowance($employee, $leave->leave_type_id, $this->workflow->chargedDays($leave), $leave->id);
            }

            $leave->update(['status' => $status]);
            $this->workflow->record($leave, $actor, $status, $values['note'] ?? null);

            return $leave;
        }, 3);

        return new LeaveRequestResource($saved->load(self::RELATIONS));
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->role === 'hr', 403);
        $filters = $this->filters($request);
        $query = $this->applyFilters(LeaveRequest::query(), $filters)->with(['employee.user', 'leaveType']);

        return response()->streamDownload(function () use ($query) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['ID', 'Employee', 'Department', 'Leave type', 'Start', 'End', 'Working days', 'Status'], escape: '');

            foreach ($query->lazyById() as $leave) {
                fputcsv($file, [
                    $leave->id,
                    $this->csvText($leave->employee->user->name),
                    $this->csvText($leave->employee->department),
                    $this->csvText($leave->leaveType->name),
                    $leave->start_date->toDateString(),
                    $leave->end_date->toDateString(),
                    array_sum($this->workflow->chargedDays($leave)),
                    $leave->status,
                ], escape: '');
            }

            fclose($file);
        }, 'leave-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|\s*[=+\-@])/u', $value) ? "'".$value : $value;
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'scope' => ['nullable', Rule::in(['mine', 'approvals'])],
            'employee_name' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'leave_type_id' => ['nullable', 'integer', 'exists:leave_types,id'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['employee_name'] ?? null, fn ($query, $name) => $query->whereHas('employee.user', fn ($users) => $users->whereLike('name', "%{$name}%")))
            ->when($filters['department'] ?? null, fn ($query, $department) => $query->whereHas('employee', fn ($employees) => $employees->where('department', $department)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['leave_type_id'] ?? null, fn ($query, $type) => $query->where('leave_type_id', $type))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('end_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('start_date', '<=', $to));
    }

    private function dateRules(): array
    {
        return ['start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date']];
    }

    private function checkDateRange(array $dates): void
    {
        if (CarbonImmutable::parse($dates['start_date'])->diffInDays(CarbonImmutable::parse($dates['end_date'])) >= 366) {
            throw ValidationException::withMessages(['end_date' => 'A leave request can span up to 366 calendar days.']);
        }
    }
}
