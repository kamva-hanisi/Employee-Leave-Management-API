<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Middleware\ActiveAccount;
use App\Http\Middleware\RequireHr;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

Route::middleware(['auth:sanctum', ActiveAccount::class])->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/overview', [WorkspaceController::class, 'overview']);
    Route::get('/balances', [WorkspaceController::class, 'balances']);
    Route::get('/options', [WorkspaceController::class, 'options']);
    Route::get('/calendar', [WorkspaceController::class, 'calendar']);
    Route::get('/notifications', [WorkspaceController::class, 'notifications']);
    Route::patch('/notifications/read', [WorkspaceController::class, 'readNotifications']);

    Route::get('/leave-requests/preview', [LeaveRequestController::class, 'preview']);
    Route::get('/leave-requests/export', [LeaveRequestController::class, 'export'])->middleware(RequireHr::class);
    Route::patch('/leave-requests/{leaveRequest}/status', [LeaveRequestController::class, 'updateStatus']);
    Route::apiResource('leave-requests', LeaveRequestController::class)->except('destroy')
        ->parameters(['leave-requests' => 'leaveRequest']);

    Route::get('/leave-types', [LeaveTypeController::class, 'index']);
    Route::get('/leave-types/{leaveType}', [LeaveTypeController::class, 'show']);

    Route::middleware(RequireHr::class)->group(function (): void {
        Route::get('/employees/options', [EmployeeController::class, 'options']);
        Route::post('/employees/{employee}/invite', [EmployeeController::class, 'invite'])->middleware('throttle:20,1');
        Route::post('/employees/{employee}/restore', [EmployeeController::class, 'restore']);
        Route::apiResource('employees', EmployeeController::class);
        Route::apiResource('leave-types', LeaveTypeController::class)->only(['store', 'update', 'destroy'])
            ->parameters(['leave-types' => 'leaveType']);
        Route::get('/holidays', [LeaveTypeController::class, 'holidays']);
        Route::post('/holidays', [LeaveTypeController::class, 'storeHoliday']);
        Route::delete('/holidays/{holiday}', [LeaveTypeController::class, 'destroyHoliday'])->whereNumber('holiday');
    });
});
