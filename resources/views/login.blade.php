<!doctype html>
<html lang="zh-Hant-TW">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#10141e">
    <title>登入｜台指期貨交易台</title>
    @vite('resources/css/app.css')
    <style>
        .login-page { background: #10141e; color: #edf2ff; min-height: 100dvh; padding: 24px; display: grid; place-items: center; }
        .login-card { background: #18202d; border: 1px solid #324052; border-radius: 16px; max-width: 420px; width: 100%; padding: clamp(24px, 6vw, 36px); }
        .login-mode { color: #8ee5db; font-size: .85rem; }
        .login-card h1 { font-size: 1.6rem; font-weight: 700; margin: 8px 0 24px; }
        .login-card label { display: block; margin: 16px 0 6px; font-weight: 600; }
        .login-card input { display: block; width: 100%; min-height: 44px; border: 1px solid #485871; border-radius: 8px; padding: 8px 12px; color: inherit; background: #101622; }
        .login-card button { width: 100%; min-height: 44px; margin-top: 24px; border-radius: 8px; background: #8ee5db; color: #102327; font-weight: 700; cursor: pointer; }
        .login-card :focus-visible { outline: 2px solid #8ee5db; outline-offset: 3px; }
        .login-card [role="alert"] { color: #ffadbb; margin-top: 12px; }
    </style>
</head>
<body class="login-page">
    <main class="login-card">
        <p class="login-mode">模擬交易</p>
        <h1>台指期貨交易台</h1>
        <form method="post" action="{{ route('login') }}" @if ($errors->any()) aria-describedby="login-errors" @endif>
            @csrf
            <label for="email">電子郵件</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
            <label for="password">密碼</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
            @if ($errors->any())
                <ul id="login-errors" role="alert">
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            @endif
            <button type="submit">登入</button>
        </form>
    </main>
</body>
</html>
