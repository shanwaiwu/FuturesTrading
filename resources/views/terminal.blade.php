<!doctype html>
<html lang="zh-Hant-TW">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#10141e">
    <title>台指期貨交易台｜模擬交易</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="terminal-body">
    <div
        id="terminal"
        data-account-id="{{ auth()->id() }}"
        data-account-name="{{ auth()->user()->name }}"
        data-login-url="{{ route('login') }}"
        data-logout-url="{{ route('logout') }}"
    ></div>
    <noscript>請啟用 JavaScript 以使用模擬交易台。</noscript>
</body>
</html>
