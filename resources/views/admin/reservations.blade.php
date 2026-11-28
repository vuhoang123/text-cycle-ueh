@extends('layouts.admin')
@section('title','Lịch nhận')
@section('content')
@php
    $statuses = ['ACTIVE'=>'Đang hiệu lực','COMPLETED'=>'Hoàn tất','CANCELLED'=>'Đã hủy','EXPIRED'=>'Hết hạn'];
    $categories = ['hub_closed'=>'Hub đóng cửa đột xuất','book_unavailable'=>'Sách hỏng hoặc thất lạc','unreachable'=>'Không liên hệ được người đặt','request'=>'Theo yêu cầu / không đến nhận','other'=>'Lý do khác'];
    $date = fn ($value, $format = 'H:i, d/m/Y') => \Carbon\Carbon::parse($value)->timezone('Asia/Ho_Chi_Minh')->format($format);
@endphp
<div class="page-heading"><div><p>Theo dõi người đặt, khoảng giờ và hạn giữ chỗ.</p></div><span class="badge outline">Giờ Việt Nam · UTC+7</span></div>
<section class="panel">
    <div class="panel-toolbar">
        <form class="filters">
            <label class="search-field"><span class="sr-only">Tìm lịch theo sách</span><input name="q" value="{{ request('q') }}" placeholder="Mã hoặc tên sách..." maxlength="100"></label>
            <label><span class="sr-only">Trạng thái lịch</span><select name="status"><option value="">Tất cả trạng thái</option>@foreach($statuses as $value=>$label)<option value="{{ $value }}" @selected(request('status')===$value)>{{ $label }}</option>@endforeach</select></label>
            <label><span class="sr-only">Từ ngày</span><input type="date" name="from" value="{{ request('from') }}"></label>
            <label><span class="sr-only">Đến ngày</span><input type="date" name="to" value="{{ request('to') }}"></label>
            <label><span class="sr-only">Cơ sở / hub</span><select name="location"><option value="">Tất cả nơi nhận / hub</option>@foreach($locations as $location)<option value="{{ $location }}" @selected(request('location')===$location)>{{ $location }}</option>@endforeach</select></label>
            <button class="button secondary">Lọc</button>
            @if(request('q')||request('status')||request('from')||request('to')||request('location'))<a class="text-link" href="{{ route('admin.reservations') }}">Xóa lọc</a>@endif
        </form>
    </div>
    <div class="panel-toolbar reservation-counts"><span class="badge outline">{{ $counts->sum() }} lịch</span>@foreach($statuses as $status=>$label)<span class="badge outline">{{ $label }} {{ $counts[$status] ?? 0 }}</span>@endforeach</div>
    <div class="table-wrap"><table>
        <thead><tr><th>SÁCH</th><th>NGƯỜI ĐẶT</th><th>NGƯỜI GIỮ / NƠI NHẬN</th><th>KHOẢNG GIỜ HẸN</th><th>HẠN GIỮ CHỖ</th><th>TRẠNG THÁI</th><th><span class="sr-only">Thao tác</span></th></tr></thead>
        <tbody>
        @forelse($reservations as $reservation)
            <tr>
                <td><a class="strong-link" href="{{ route('admin.book',$reservation->book_id) }}">{{ $reservation->title }}</a><small class="cell-note code">{{ $reservation->code }}</small></td>
                <td>{{ $reservation->name }}<small class="cell-note">{{ $reservation->student_code }}</small></td>
                <td>@if($reservation->pickup['holder_name'] ?? null){{ $reservation->pickup['holder_name'] }}<small class="cell-note">{{ $reservation->pickup_location }}</small>@else{{ $reservation->pickup_location }}@endif</td>
                <td class="nowrap">{{ $date($reservation->starts_at,'H:i') }}–{{ $date($reservation->ends_at,'H:i') }}<small class="cell-note">{{ $date($reservation->starts_at,'d/m/Y') }}</small></td>
                <td class="nowrap">{{ $date($reservation->expires_at) }}</td>
                <td><x-status :value="$reservation->status"/></td>
                <td><button type="button" class="row-link" data-dialog="reservation-{{ $reservation->id }}">Xem<span class="sr-only"> lịch {{ $reservation->code }} của {{ $reservation->name }}</span></button></td>
            </tr>
        @empty
            <tr><td colspan="7"><div class="empty"><h3>Không có lịch phù hợp</h3><p>Thử đổi bộ lọc hoặc quay lại khi có lịch nhận mới.</p></div></td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $reservations->links('partials.pagination') }}
</section>
<div class="inline-tip">Đặt lịch không trừ point. Lịch quá hạn được kiểm tra trên server; hủy lịch không thay đổi người đang giữ sách.</div>
@foreach($details as $reservation)
    @php
        $detailId = 'reservation-'.$reservation->id;
        $cancelId = 'cancel-'.$reservation->id;
        $pickup = $reservation->pickup;
        $cancelledBy = $reservation->cancelled_by_name ? (($reservation->cancelled_by_role === 'admin' ? 'Admin · ' : '').$reservation->cancelled_by_name) : null;
    @endphp
    <dialog id="{{ $detailId }}" class="dialog drawer reservation-drawer" aria-labelledby="{{ $detailId }}-title">
        <div class="dialog-heading"><h2 id="{{ $detailId }}-title">Chi tiết lịch</h2><button type="button" class="icon-button" data-close aria-label="Đóng chi tiết lịch" autofocus>×</button></div>
        <div class="dialog-body">
            <div class="reservation-book">
                @if($reservation->cover_path)<img src="{{ route('admin.books.image',[$reservation->book_id,'cover']) }}" alt="Bìa {{ $reservation->title }}">@else<div class="reservation-cover-placeholder">Chưa có ảnh</div>@endif
                <div><a class="strong-link" href="{{ route('admin.book',$reservation->book_id) }}">{{ $reservation->title }}</a><p class="muted">{{ $reservation->code }} · {{ $reservation->author ?: 'Chưa rõ tác giả' }}</p><x-status :value="$reservation->status"/></div>
            </div>
            @if($reservation->status==='CANCELLED')
                <section class="reservation-section"><h3>Lý do hủy</h3><div class="notice error"><strong>{{ $categories[$reservation->cancellation_category] ?? 'Chưa lưu nhóm lý do' }}</strong><p class="reservation-reason">{{ $reservation->cancellation_reason ?: 'Chưa lưu lý do cụ thể.' }}</p><small>{{ $cancelledBy ? 'Hủy bởi '.$cancelledBy : 'Chưa lưu người hủy' }}@if($reservation->cancelled_at) · {{ $date($reservation->cancelled_at) }}@endif · Không trừ point.</small></div></section>
                <section class="reservation-section"><h3>Kết quả thông báo</h3><dl class="reservation-facts"><div><dt>Người đặt · {{ $reservation->name }}</dt><dd class="muted">Chưa gửi</dd></div><div><dt>{{ ($pickup['holder_name'] ?? null) ?: $reservation->pickup_location }}</dt><dd class="muted">Chưa gửi</dd></div></dl><p class="muted">Demo chưa cấu hình kênh gửi thông báo.</p></section>
            @endif
            <section class="reservation-section"><h3>Lịch hẹn</h3><dl class="reservation-facts">
                <div><dt>Hẹn nhận</dt><dd>{{ $date($reservation->starts_at,'H:i') }}–{{ $date($reservation->ends_at,'H:i') }}, {{ $date($reservation->starts_at,'d/m/Y') }}</dd></div>
                <div><dt>Giữ chỗ đến</dt><dd>{{ $date($reservation->expires_at) }}</dd></div>
                <div><dt>Nơi nhận</dt><dd>{{ $reservation->pickup_location }}</dd></div>
                <div><dt>Người giữ khi đặt</dt><dd>{{ ($pickup['holder_name'] ?? null) ?: (($pickup['hub_name'] ?? null) ? 'Hub (chưa bàn giao)' : 'Chưa lưu thông tin') }}</dd></div>
            </dl></section>
            <section class="reservation-section"><h3>Liên hệ</h3><dl class="reservation-facts">
                <div><dt>Người đặt</dt><dd>{{ $reservation->name }}<small class="cell-note">{{ $reservation->student_code }}</small></dd></div>
                <div><dt>Điện thoại / liên hệ người đặt</dt><dd>{{ $reservation->contact ?: 'Chưa cập nhật' }}</dd></div>
                <div><dt>{{ ($pickup['holder_name'] ?? null) ? 'Liên hệ người giữ' : 'Kênh liên hệ hub' }}</dt><dd>{{ ($pickup['holder_contact'] ?? null) ?: (($pickup['hub_contact'] ?? null) ?: 'Chưa lưu thông tin') }}</dd></div>
            </dl></section>
            @if($reservation->status!=='CANCELLED')<section class="reservation-section"><h3>Lý do hủy</h3><p class="muted">Chưa hủy. Lý do hiển thị ở đây khi lịch bị hủy.</p></section>@endif
            <section class="reservation-section"><h3>Lịch sử</h3><ol class="reservation-history">
                <li><time>{{ $date($reservation->created_at,'d/m/Y H:i') }}</time> · Người đặt tạo lịch</li>
                @if($reservation->status==='CANCELLED')<li>@if($reservation->cancelled_at)<time>{{ $date($reservation->cancelled_at,'d/m/Y H:i') }}</time> · @endif{{ $cancelledBy ? $cancelledBy.' hủy lịch' : 'Đã hủy lịch (chưa lưu người hủy)' }}</li>
                @elseif($reservation->status==='COMPLETED')<li><time>{{ $date($reservation->updated_at,'d/m/Y H:i') }}</time> · Đã bàn giao sách · Trừ {{ $reservation->cost }} point</li>
                @else<li><time>{{ $date($reservation->expires_at,'d/m/Y H:i') }}</time> · {{ $reservation->status==='EXPIRED' ? 'Đã hết hạn giữ chỗ' : 'Hạn giữ chỗ' }}</li>@endif
            </ol></section>
        </div>
        <div class="dialog-actions reservation-actions">
            @if($reservation->status==='ACTIVE')<button type="button" class="button danger-outline" data-dialog="{{ $cancelId }}" data-replace-dialog>Hủy lịch (xử lý ngoại lệ)</button><p class="muted">Không trừ point. Chỉ dùng khi cần xử lý ngoại lệ.</p>@else<button type="button" class="button secondary" disabled>{{ ['CANCELLED'=>'Lịch đã hủy','COMPLETED'=>'Đã hoàn tất bàn giao','EXPIRED'=>'Lịch đã hết hạn'][$reservation->status] }}</button>@endif
        </div>
    </dialog>
    @if($reservation->status==='ACTIVE' || old('_dialog')===$cancelId)
    <dialog id="{{ $cancelId }}" class="dialog" aria-labelledby="{{ $cancelId }}-title">
        <form method="post" action="{{ route('admin.reservations.cancel',$reservation->id) }}" data-confirmation-form>
            @csrf<input type="hidden" name="_dialog" value="{{ $cancelId }}">
            <div class="dialog-heading"><h2 id="{{ $cancelId }}-title">Hủy lịch {{ $reservation->code }}</h2><button type="button" class="icon-button" data-close aria-label="Đóng">×</button></div>
            <div class="dialog-body">
                @if(old('_dialog')===$cancelId)<x-errors/>@endif
                @if($reservation->status!=='ACTIVE')<div class="notice warning">Lịch không còn hiệu lực. Xem chi tiết để biết trạng thái hiện tại.</div>@endif
                <div class="summary-box"><strong>{{ $reservation->title }}</strong><span>Người đặt: {{ $reservation->name }} · {{ $reservation->pickup_location }}</span><span>Hẹn nhận {{ $date($reservation->starts_at,'H:i') }}–{{ $date($reservation->ends_at,'H:i') }}, {{ $date($reservation->starts_at,'d/m/Y') }}</span></div>
                <label>Lý do hủy <span class="required">*</span><select name="category" required><option value="">Chọn lý do</option>@foreach($categories as $value=>$label)<option value="{{ $value }}" @selected(old('_dialog')===$cancelId && old('category')===$value)>{{ $label }}</option>@endforeach</select></label>
                <label>Ghi chú cụ thể <span class="required">*</span><textarea name="reason" rows="3" required maxlength="1000" placeholder="Ví dụ: Hub nghỉ đột xuất, xin lỗi vì bất tiện...">{{ old('_dialog')===$cancelId?old('reason'):'' }}</textarea></label>
                <div class="notice info">Không trừ point. Chọn hub đóng hoặc sách hỏng sẽ khóa nhận đặt mới cho cuốn này; không tự mở lại.</div>
                <p class="muted">Lý do được lưu trong chi tiết lịch. Demo chưa gửi thông báo cho người liên quan.</p>
            </div>
            <div class="dialog-actions"><button type="button" class="button secondary" data-dialog="{{ $detailId }}" data-replace-dialog>Quay lại chi tiết</button><button class="button danger" @disabled($reservation->status!=='ACTIVE')>Xác nhận hủy lịch</button></div>
        </form>
    </dialog>
    @endif
@endforeach
@endsection
