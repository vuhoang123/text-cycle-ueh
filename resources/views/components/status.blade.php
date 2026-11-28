@props(['value'])
@php($labels = ['PENDING'=>['amber','Chờ duyệt'],'REJECTED'=>['red','Từ chối'],'APPROVED_AWAITING_QR'=>['blue','Chờ dán QR'],'ACTIVE'=>['green','Đang hiệu lực'],'ARCHIVED'=>['gray','Ngừng lưu thông'],'COMPLETED'=>['green','Hoàn tất'],'CANCELLED'=>['gray','Đã hủy'],'EXPIRED'=>['amber','Hết hạn']])
<span {{ $attributes->class(['badge', $labels[$value][0] ?? 'gray']) }}>{{ $labels[$value][1] ?? $value }}</span>
