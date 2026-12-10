<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SessionController
{
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:72'],
        ], [
            'email.required' => '請輸入帳號電子郵件。',
            'email.email' => '請輸入有效的電子郵件。',
            'email.max' => '電子郵件長度超出限制。',
            'password.required' => '請輸入密碼。',
            'password.string' => '請輸入有效的密碼。',
            'password.max' => '密碼長度超出限制。',
        ]);
        $credentials['email'] = Str::lower($credentials['email']);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => '帳號或密碼不正確。']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('terminal'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
