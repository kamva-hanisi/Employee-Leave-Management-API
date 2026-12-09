<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $user = User::query()->where('email', Str::lower($credentials['email']))->where('active', true)->first()
            ?? User::query()->where('email', $credentials['email'])->where('active', true)->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }

        return response()->json([
            'token' => $user->createToken('leavedesk', expiresAt: now()->addDay())->plainTextToken,
            'user' => $user->load('employee'),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = $this->activeUser($credentials['email']);
        if ($user) {
            try {
                Password::sendResetLink(['email' => $user->email, 'active' => true]);
            } catch (Throwable $error) {
                report($error);
            }
        }

        return response()->json(['message' => 'If the account is active, a password link will be sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);

        $user = $this->activeUser($credentials['email']);
        $status = $user ? Password::reset(
            [...$credentials, 'email' => $user->email, 'active' => true],
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password) {
                    $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                    $user->tokens()->delete();
                });
                event(new PasswordReset($user));
            }
        ) : Password::INVALID_USER;

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This password link is invalid or expired. Request a new link.']);
        }

        return response()->json(['message' => 'Password set. You can now sign in.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()->load('employee')]);
    }

    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    private function activeUser(string $email): ?User
    {
        return User::query()->where('active', true)->whereIn('email', array_unique([$email, Str::lower($email)]))->first();
    }
}
