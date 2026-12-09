<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return EmployeeResource::collection(Employee::query()->with(['user', 'manager.user'])
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->whereHas('user',
                fn ($users) => $users->where(fn ($matching) => $matching->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%"))))
            ->latest('id')->paginate($filters['per_page'] ?? 10));
    }

    public function options(): array
    {
        return [
            'managers' => Employee::query()->whereHas('user', fn (Builder $users) => $users
                ->whereIn('role', ['manager', 'hr'])->where('active', true))
                ->with('user')->get()->sortBy('user.name', SORT_NATURAL | SORT_FLAG_CASE)
                ->map(fn (Employee $employee) => ['id' => $employee->id, 'name' => $employee->user->name])->values(),
            'departments' => Employee::query()->select('department')->distinct()->orderBy('department')->pluck('department'),
        ];
    }

    public function show(Employee $employee): EmployeeResource
    {
        return new EmployeeResource($employee->load(['user', 'manager.user']));
    }

    public function store(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $values = $this->validateEmployee($request);
        $employee = DB::transaction(function () use ($values) {
            $this->checkManager($values['manager_id'] ?? null);
            $user = User::create([
                'name' => $values['name'], 'email' => $values['email'],
                'role' => $values['role'], 'password' => Str::random(64),
            ]);

            return $user->employee()->create($this->profile($values))->load(['user', 'manager.user']);
        }, 3);

        $sent = $this->sendInvite($employee->user);

        return (new EmployeeResource($employee))->additional(['invitation_sent' => $sent])->response()->setStatusCode(201);
    }

    public function update(Request $request, Employee $employee): EmployeeResource
    {
        $values = $this->validateEmployee($request, $employee);
        DB::transaction(function () use ($request, $employee, $values) {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $user = User::query()->lockForUpdate()->findOrFail($employee->user_id);
            abort_if($user->id === $request->user()->id && $values['role'] !== 'hr', 422, 'You cannot change your own HR role.');
            if ($values['role'] === 'employee' && Employee::query()->where('manager_id', $employee->id)->exists()) {
                throw ValidationException::withMessages(['role' => 'Reassign this manager’s direct reports first.']);
            }

            $this->checkManager($values['manager_id'] ?? null, $employee->id);
            $user->update(['name' => $values['name'], 'role' => $values['role']]);
            $employee->update($this->profile($values));
        }, 3);

        return new EmployeeResource($employee->refresh()->load(['user', 'manager.user']));
    }

    public function destroy(Request $request, Employee $employee)
    {
        $this->setActive($request, $employee, false);

        return response()->noContent();
    }

    public function restore(Request $request, Employee $employee): EmployeeResource
    {
        $this->setActive($request, $employee, true);

        return new EmployeeResource($employee->refresh()->load(['user', 'manager.user']));
    }

    public function invite(Employee $employee)
    {
        abort_unless($employee->user->active, 409, 'Restore this employee before sending an invitation.');
        $sent = $this->sendInvite($employee->user);

        return response()->json(['message' => $sent ? 'Password setup link sent.' : 'The link could not be sent. Check mail settings or retry shortly.'], $sent ? 200 : 503);
    }

    private function validateEmployee(Request $request, ?Employee $employee = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            ...($employee === null ? ['email' => ['required', 'email', 'max:255', 'unique:users,email']] : []),
            'role' => ['required', Rule::in(['employee', 'manager', 'hr'])],
            'department' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'manager_id' => ['nullable', 'integer', 'exists:employees,id'],
            'workdays' => ['required', 'array', 'min:1', 'max:7'],
            'workdays.*' => ['required', 'integer', 'between:1,7', 'distinct'],
        ]);
    }

    private function profile(array $values): array
    {
        return [
            'department' => $values['department'],
            'phone' => $values['phone'] ?? null,
            'manager_id' => $values['manager_id'] ?? null,
            'workdays' => array_values(array_map('intval', $values['workdays'])),
        ];
    }

    private function checkManager(?int $managerId, ?int $employeeId = null): void
    {
        if ($managerId === null) {
            return;
        }

        $manager = Employee::query()->with('user')->lockForUpdate()->findOrFail($managerId);
        if (! $manager->user->active || ! in_array($manager->user->role, ['manager', 'hr'], true)) {
            throw ValidationException::withMessages(['manager_id' => 'Choose an active manager or HR user.']);
        }

        $seen = $employeeId === null ? [] : [$employeeId => true];
        while ($manager) {
            if (isset($seen[$manager->id])) {
                throw ValidationException::withMessages(['manager_id' => 'Manager assignments cannot form a loop.']);
            }
            $seen[$manager->id] = true;
            $manager = $manager->manager()->lockForUpdate()->first();
        }
    }

    private function setActive(Request $request, Employee $employee, bool $active): void
    {
        abort_if($employee->user_id === $request->user()->id, 422, 'You cannot archive your own account.');

        DB::transaction(function () use ($request, $employee, $active) {
            $actors = User::query()->whereIn('id', [$request->user()->id, $employee->user_id])->orderBy('id')
                ->lockForUpdate()->get()->keyBy('id');
            $actor = $actors[$request->user()->id];
            abort_unless($actor->active && $actor->role === 'hr', 403);
            $user = $actors[$employee->user_id];
            $user->update(['active' => $active]);
            if (! $active) {
                $user->tokens()->delete();
            }
        }, 3);
    }

    private function sendInvite(User $user): bool
    {
        try {
            return Password::sendResetLink(['email' => $user->email, 'active' => true]) === Password::RESET_LINK_SENT;
        } catch (Throwable $error) {
            report($error);

            return false;
        }
    }
}
