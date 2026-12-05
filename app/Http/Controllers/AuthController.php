<?php

namespace App\Http\Controllers;

use App\Support\AccountEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route('dashboard.index');
        }

        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        // Fail closed if legacy data contains multiple case-equivalent identities.
        // Keep Laravel's password verification, rehashing and remember-token flow.
        $matches = AccountEmail::matching($credentials['email'])->limit(2)->pluck('id');
        $login = [
            'password' => $credentials['password'],
            static fn (Builder $query) => $query
                ->whereKey($matches->count() === 1 ? $matches->first() : -1)
                ->whereRaw('LOWER(email) = LOWER(?)', [$credentials['email']]),
        ];

        if (! Auth::attempt($login, $remember)) {
            return back()
                ->withErrors(['email' => 'Email atau password tidak valid.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard.index'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
