<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('leave:hr {email} {--name=} {--department=HR}', function () {
    $email = Str::lower(trim($this->argument('email')));
    $name = $this->option('name');
    $department = $this->option('department');
    $validated = Validator::make(compact('email', 'name', 'department'), [
        'email' => ['required', 'email', 'max:255'],
        'name' => ['nullable', 'string', 'max:255'],
        'department' => ['required', 'string', 'max:255'],
    ]);
    if ($validated->fails()) {
        $this->error($validated->errors()->first());

        return 1;
    }

    $user = DB::transaction(function () use ($email, $name, $department) {
        $user = User::firstOrCreate(['email' => $email], [
            'name' => $name ?: $email, 'password' => Str::random(64),
        ]);
        $user->update(['role' => 'hr', 'active' => true]);
        $user->employee()->firstOrCreate([], ['department' => $department]);

        return $user;
    });

    $status = Password::sendResetLink(['email' => $user->email, 'active' => true]);
    if ($status !== Password::RESET_LINK_SENT) {
        $this->error('HR access is enabled. Password link status: '.trans($status));

        return 1;
    }

    $this->info('HR access is enabled and a password setup link was sent.');

    return 0;
})->purpose('Create or enable an HR account and send a password setup link');
