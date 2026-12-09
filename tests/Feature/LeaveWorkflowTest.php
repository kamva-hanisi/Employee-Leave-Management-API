<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_manager_and_hr_complete_a_leave_request(): void
    {
        $manager = $this->employee('manager');
        $employee = $this->employee(manager: $manager);
        $coworker = $this->employee();
        $otherTeam = $this->employee(department: 'Finance');
        $hr = $this->employee('hr');
        $type = LeaveType::create(['name' => 'Annual', 'annual_days' => 3, 'active' => true]);

        Sanctum::actingAs($hr->user);
        $this->postJson('/api/holidays', ['name' => 'New Year', 'date' => '2027-01-01'])->assertCreated();

        Sanctum::actingAs($employee->user);
        $this->getJson('/api/employees')->assertForbidden();
        $this->getJson('/api/leave-requests?scope=approvals')->assertForbidden();
        $this->getJson('/api/leave-requests/preview?start_date=2027-01-01&end_date=2027-01-05')->assertJsonPath('days', 2);
        $leave = $this->postJson('/api/leave-requests', $this->dates($type, '2027-01-01', '2027-01-05'))
            ->assertCreated()->assertJsonPath('data.employee.id', $employee->id)->assertJsonPath('data.days', 2)->json('data.id');
        $this->getJson('/api/balances?year=2027')->assertJsonPath('data.0.available', 1);
        $this->postJson('/api/leave-requests', $this->dates($type, '2027-01-05', '2027-01-05'))->assertUnprocessable();
        $this->postJson('/api/leave-requests', $this->dates($type, '2027-01-06', '2027-01-07'))->assertUnprocessable();
        $this->patchJson("/api/leave-requests/$leave/status", ['status' => 'approved'])->assertForbidden();

        Sanctum::actingAs($coworker->user);
        $this->getJson("/api/leave-requests/$leave")->assertForbidden();
        $this->getJson('/api/leave-requests')->assertJsonCount(0, 'data');

        Sanctum::actingAs($manager->user);
        $this->getJson('/api/leave-requests?scope=approvals')->assertJsonPath('data.0.id', $leave);
        $this->getJson('/api/notifications')->assertJsonPath('unread', 1);
        $this->patchJson('/api/notifications/read')->assertNoContent();
        $this->getJson('/api/notifications')->assertJsonPath('unread', 0);
        $this->patchJson("/api/leave-requests/$leave/status", ['status' => 'rejected'])->assertUnprocessable();
        $this->patchJson("/api/leave-requests/$leave/status", ['status' => 'approved', 'note' => 'Coverage arranged'])
            ->assertOk()->assertJsonPath('data.events.1.actor', $manager->user->name);
        $this->patchJson("/api/leave-requests/$leave/status", ['status' => 'approved'])->assertConflict();

        Sanctum::actingAs($employee->user);
        $this->getJson('/api/notifications')->assertJsonPath('data.0.data.action', 'approved');
        $this->getJson('/api/balances?year=2027')->assertJsonPath('data.0.approved', 2);
        $this->patchJson("/api/leave-requests/$leave", $this->dates($type, '2027-01-04', '2027-01-04'))->assertConflict();
        $calendar = '/api/calendar?from=2027-01-01&to=2027-01-31';
        $this->getJson($calendar)->assertJsonPath('data.0.id', $leave)->assertJsonMissingPath('data.0.reason');

        Sanctum::actingAs($otherTeam->user);
        $this->getJson($calendar)->assertJsonCount(0, 'data');

        Sanctum::actingAs($hr->user);
        $report = $this->get('/api/leave-requests/export?department=Engineering&status=approved&to=2027-01-31')->assertOk();
        $this->assertStringContainsString($employee->user->name, $report->streamedContent());
        $this->patchJson("/api/leave-requests/$leave/status", ['status' => 'cancelled', 'note' => 'Dates changed'])
            ->assertOk()->assertJsonPath('data.events.2.action', 'cancelled');
        $this->deleteJson('/api/employees/'.$employee->id)->assertNoContent();
        $this->getJson("/api/leave-requests/$leave")->assertOk()->assertJsonPath('data.status', 'cancelled');

        Sanctum::actingAs($employee->user->refresh());
        $this->getJson('/api/me')->assertForbidden();
    }

    public function test_overview_totals_and_options_are_independent_of_pagination(): void
    {
        $employee = $this->employee();
        $type = LeaveType::create(['name' => 'Special', 'active' => true]);
        for ($i = 1; $i <= 13; $i++) {
            LeaveType::create(['name' => "Type $i", 'active' => true]);
            $employee->leaveRequests()->create([
                ...$this->dates($type, '2027-02-08', '2027-02-08'),
                'status' => 'pending',
            ]);
        }

        Sanctum::actingAs($employee->user);
        $this->getJson('/api/leave-requests?page=2')->assertJsonCount(3, 'data');
        $this->getJson('/api/overview')->assertJsonPath('pending', 13)->assertJsonCount(5, 'recent');
        $this->getJson('/api/leave-types?page=2')->assertJsonCount(4, 'data');
        $this->getJson('/api/options')->assertJsonCount(14, 'leave_types');
    }

    public function test_hr_can_invite_staff_and_password_links_can_only_be_used_once(): void
    {
        Notification::fake();
        $hr = $this->employee('hr');
        Sanctum::actingAs($hr->user);
        $this->postJson('/api/register', [])->assertNotFound();
        $this->postJson('/api/employees', [
            'name' => 'New employee', 'email' => 'new@example.com', 'role' => 'employee', 'department' => 'HR',
            'manager_id' => $hr->id, 'workdays' => [1, 2, 3, 4, 5],
        ])->assertCreated()->assertJsonPath('invitation_sent', true);

        $user = User::whereEmail('new@example.com')->firstOrFail();
        $notification = Notification::sent($user, ResetPassword::class)->sole();
        $credentials = [
            'email' => $user->email, 'token' => $notification->token,
            'password' => 'Testing-password-2027', 'password_confirmation' => 'Testing-password-2027',
        ];
        $this->postJson('/api/reset-password', $credentials)->assertOk();
        $this->postJson('/api/reset-password', $credentials)->assertUnprocessable();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => $credentials['password']])
            ->assertOk()->assertJsonPath('user.role', 'employee')->assertJsonStructure(['token']);
    }

    public function test_withdrawal_releases_reservations_across_calendar_years(): void
    {
        $employee = $this->employee();
        $type = LeaveType::create(['name' => 'Annual', 'annual_days' => 3, 'active' => true]);
        Sanctum::actingAs($employee->user);
        $id = $this->postJson('/api/leave-requests', $this->dates($type, '2026-12-31', '2027-01-01'))
            ->assertCreated()->assertJsonPath('data.days', 2)->json('data.id');
        $this->getJson('/api/balances?year=2026')->assertJsonPath('data.0.available', 2);
        $this->getJson('/api/balances?year=2027')->assertJsonPath('data.0.available', 2);
        $this->patchJson("/api/leave-requests/$id/status", ['status' => 'withdrawn'])->assertOk();
        $this->getJson('/api/balances?year=2027')->assertJsonPath('data.0.available', 3);
    }

    private function employee(string $role = 'employee', ?Employee $manager = null, string $department = 'Engineering'): Employee
    {
        $user = User::factory()->create(['role' => $role, 'active' => true]);

        return $user->employee()->create(['department' => $department, 'manager_id' => $manager?->id])->load('user');
    }

    private function dates(LeaveType $type, string $start, string $end): array
    {
        return ['leave_type_id' => $type->id, 'start_date' => $start, 'end_date' => $end, 'reason' => 'Planned time away'];
    }
}
