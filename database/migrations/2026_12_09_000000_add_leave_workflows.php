<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('employee')->index();
            $table->boolean('active')->default(true);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->json('workdays')->nullable();
        });

        Schema::table('leave_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('annual_days')->nullable();
            $table->boolean('active')->default(true);
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->json('days_by_year')->nullable();
            $table->index(['employee_id', 'status', 'start_date', 'end_date'], 'leave_requests_employee_status_dates');
        });

        Schema::create('leave_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name');
        });

        Schema::create('leave_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        $demo = DB::table('users')->where('email', 'demo@example.com')->where('name', 'Demo Employee')->first();
        if ($demo && password_verify('password', $demo->password)) {
            DB::table('users')->where('id', $demo->id)->update(['active' => false]);
            DB::table('personal_access_tokens')->where('tokenable_type', 'App\\Models\\User')
                ->where('tokenable_id', $demo->id)->delete();
        }
    }

    public function down(): void
    {
        // MySQL can replace an implicit foreign-key index with the composite index.
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $hasEmployeeIndex = collect(Schema::getIndexes('leave_requests'))->contains(
                fn (array $index) => $index['name'] !== 'leave_requests_employee_status_dates'
                    && ($index['columns'][0] ?? null) === 'employee_id'
            );

            if (! $hasEmployeeIndex) {
                Schema::table('leave_requests', function (Blueprint $table) {
                    $table->index('employee_id', 'leave_requests_employee_id_foreign');
                });
            }
        }

        Schema::dropIfExists('notifications');
        Schema::dropIfExists('leave_events');
        Schema::dropIfExists('leave_holidays');

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropIndex('leave_requests_employee_status_dates');
            $table->dropColumn('days_by_year');
        });
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn(['annual_days', 'active']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_id');
            $table->dropColumn('workdays');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'active']);
        });
    }
};
