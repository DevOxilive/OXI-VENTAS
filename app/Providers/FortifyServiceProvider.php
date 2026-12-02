<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {

        Fortify::loginView(function () {
            return Inertia::render('Auth/Login');
        });

        Fortify::authenticateUsing(function (Request $request) {
            $request->merge([
                'email' => trim((string) $request->input('email')),
            ]);

            $request->validate([
                'email' => ['required', 'string'],
                'password' => ['required', 'string'],
            ]);

            $user = User::with(['role', 'employee'])
                ->where('email', $request->email)
                ->first();

            if (! $user || ! Hash::check($request->password, $user->password)) {
                throw ValidationException::withMessages([
                    'email' => __('auth.failed'),
                ]);
            }

            if (! $user->is_active || $user->employee?->employment_status === 'Inactivo') {
                throw ValidationException::withMessages([
                    'email' => 'Tu usuario se encuentra inactivo. Solicita apoyo a un administrador.',
                ]);
            }

            session([
                'branch_id' => null,
            ]);

            return $user;
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(
                Str::lower(trim((string) $request->input(Fortify::username()))) . '|' . $request->ip()
            );

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
