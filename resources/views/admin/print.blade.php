@extends('layouts.admin')
@section('title','In QR')
@section('content')
<a class="back-link" href="{{ route('admin.book',$book->id) }}">‹ Quay lại hồ sơ sách</a><div class="page-heading"><div><h1>Nhãn QR của cuốn sách</h1><p>In lại giữ nguyên mã. In QR chưa kích hoạt sách hoặc thưởng point.</p></div><button class="button" data-print>In nhãn QR</button></div><section class="qr-print panel"><div class="print-label"><strong>SMART TEXT-CYCLE</strong><div class="qr-image">{!! $svg !!}</div><b>{{ $book->code }}</b><p>{{ $book->title }}</p><small>Quét bằng ứng dụng Smart Text-Cycle</small></div></section><div class="inline-tip">Sau khi dán QR đúng cuốn, quay lại hồ sơ và xác nhận đã dán.</div>
@endsection
