<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>Đăng nhập Admin · Smart Text-Cycle</title><link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}"><script src="{{ asset('admin.js') }}" defer></script></head>
<body class="auth-page"><main class="auth-shell">
<section class="auth-brand" aria-label="Smart Text-Cycle">
<div class="auth-brand-content">
<div class="auth-brand-identity"><img src="{{ asset('brand-mark.png') }}" alt="" width="102" height="116"><div><p class="auth-brand-name">Smart Text-Cycle</p><p class="auth-brand-tagline">Sách cũ trao tay, tri thức tiếp nối.</p></div></div>
<div class="auth-brand-message"><p class="auth-brand-caption">CÙNG TIẾP NỐI TRI THỨC</p><h2>Mỗi cuốn sách.<br>Một hành trình mới.</h2></div>
</div>
<div class="auth-brand-scene" aria-hidden="true">
<img class="auth-book-cycle" src="{{ asset('login-book-cycle.svg') }}" alt="" width="960" height="560">
<div class="auth-campus"><img src="{{ asset('login-campus.svg') }}" alt="" width="1000" height="260"></div>
</div>
</section>
<section class="auth-form"><div class="auth-form-inner"><p class="auth-role">QUẢN TRỊ VIÊN</p><h1>Chào mừng trở lại.</h1><p class="lead">Đăng nhập bằng email và mật khẩu Admin được cấp quyền.</p>
@if(session('status'))<div class="notice success" role="status">{{ session('status') }}</div>@endif<x-errors/>
<form method="post" action="{{ route('login.store') }}">@csrf
<label for="email">Email Admin<span class="auth-input"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="m3 6 9 7 9-7"/></svg><input id="email" type="email" name="email" autocomplete="username" required maxlength="254" value="{{ old('email') }}" placeholder="admin@example.com" autofocus></span></label>
<label for="password">Mật khẩu<span class="auth-input"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M7 10V7a5 5 0 0 1 10 0v3m-5 5v2"/></svg><input id="password" type="password" name="password" autocomplete="current-password" required maxlength="255" placeholder="Nhập mật khẩu"><button type="button" class="auth-password-toggle" data-password-toggle="password" aria-controls="password" aria-label="Hiện mật khẩu" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="password-slash" d="m3 3 18 18"/></svg></button></span></label>
<button class="button full-button auth-submit">Đăng nhập<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h16m-7-7 7 7-7 7"/></svg></button>
</form>
<div class="auth-divider" aria-hidden="true"><img src="{{ asset('brand-leaf.png') }}" alt="" width="30" height="36"></div><p class="auth-security"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 10 10-10 10L2 12Z"/></svg>Chỉ tài khoản Admin đăng nhập mới được truy cập.</p>
</div></section></main></body></html>
