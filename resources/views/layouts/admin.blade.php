<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>@yield('title') · Smart Text-Cycle</title><link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}"><script src="{{ asset('admin.js') }}" defer></script></head>
<body data-open-dialog="{{ $errors->any() ? old('_dialog') : (session('open_reservation') ? 'reservation-'.session('open_reservation') : '') }}">
<a class="skip" href="#content">Đến nội dung</a>
<aside class="sidebar"><a class="brand sidebar-brand" href="{{ route('admin.books') }}"><img src="{{ asset('brand-mark.png') }}" alt="" width="30" height="36"><span>Smart Text-Cycle<small>Admin</small></span></a>
<nav aria-label="Điều hướng chính">
@foreach(['books' => 'Kiểm duyệt sách', 'reservations' => 'Lịch nhận sách', 'students' => 'Sinh viên', 'hubs' => 'Hub', 'points' => 'Point'] as $key => $label)
<a href="{{ route('admin.'.$key) }}" class="nav-item {{ request()->is('admin/'.$key.'*') ? 'active' : '' }}" @if(request()->is('admin/'.$key.'*')) aria-current="page" @endif>{{ $label }}</a>
@endforeach</nav>
<div class="sidebar-bottom"><span class="semester-dot"></span><span>{{ $semester->code }}<small>Kỳ đang hoạt động</small></span></div></aside>
<div class="app"><header class="topbar"><h1 class="page-title">@yield('heading', View::getSection('title'))</h1><details class="account-menu"><summary class="avatar" aria-label="Tài khoản Admin">AD</summary><div class="account-popover"><strong>{{ auth()->user()->name }}</strong><form method="post" action="{{ route('logout') }}">@csrf<button class="button secondary">Đăng xuất</button></form></div></details></header>
<main id="content" tabindex="-1">
@if($demo)<div class="demo-banner"><span>DỮ LIỆU MẪU</span> Môi trường demo. Các thông số point và ĐRL dùng để thử luồng.</div>@endif
@if(session('status'))<div class="notice success" role="status">{{ session('status') }}</div>@endif
@if($errors->any() && !old('_dialog'))<x-errors />@endif
@yield('content')
</main></div>
<dialog id="action-confirm" class="dialog confirm-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-description"><span class="confirm-symbol" aria-hidden="true"></span><h2 id="confirm-title">Xác nhận</h2><p id="confirm-description"></p><div class="confirm-choices"><button type="button" class="button secondary" data-close autofocus>Hủy</button><button type="button" class="button" id="confirm-submit">Xác nhận</button></div></dialog>
</body></html>
