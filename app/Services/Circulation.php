<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class Circulation
{
    public static function isAvailable(object $book): bool
    {
        return $book->status === 'ACTIVE' && $book->applied_at && $book->is_lendable
            && ($book->holder_id ? ($book->holder_active && $book->handover_campus) : $book->hub_active);
    }

    public function semester(bool $lock = false): object
    {
        $query = DB::table('semesters')->where('is_active', true);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public function expire(): void
    {
        DB::table('reservations')->where('status', 'ACTIVE')->where('expires_at', '<=', now())
            ->update(['status' => 'EXPIRED', 'updated_at' => now()]);
    }

    public function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['action' => $message]);
        }
    }

    public function event(int $bookId, string $description): void
    {
        DB::table('book_events')->insert(['book_id' => $bookId, 'actor_id' => Auth::id(), 'description' => $description, 'created_at' => now()]);
    }

    public function bookAction(int $id, string $action, array $data): void
    {
        DB::transaction(function () use ($id, $action, $data) {
            $semester = $this->semester(true);
            $this->expire();
            $book = DB::table('books')->where('id', $id)->lockForUpdate()->firstOrFail();
            $updates = ['updated_at' => now()];
            if (in_array($action, ['approve', 'reject'])) {
                $this->ensure($book->status === 'PENDING', 'Chỉ kiểm duyệt hồ sơ đang chờ duyệt.');
                if ($action === 'approve') {
                    $this->ensure((bool) ($book->cover_path && $book->copyright_path && Storage::disk()->exists($book->cover_path) && Storage::disk()->exists($book->copyright_path)), 'Bổ sung ảnh bìa và trang xuất bản trước khi duyệt.');
                    $this->ensure(! empty($data['confirmed']), 'Cần xác nhận đã đối chiếu hồ sơ.');
                    $updates += ['status' => 'APPROVED_AWAITING_QR', 'rejection_reason' => null];
                } else {
                    $this->ensure(! empty($data['reason']), 'Cần nhập lý do từ chối.');
                    $updates += ['status' => 'REJECTED', 'rejection_reason' => $data['reason']];
                }
            } elseif ($action === 'apply') {
                if ($book->applied_at) {
                    return; // An Applied retry must not create another reward.
                }
                $this->ensure($book->status === 'APPROVED_AWAITING_QR' && (bool) $book->qr_token, 'Cần duyệt và tạo QR trước khi xác nhận đã dán.');
                $hub = DB::table('hubs')->where('id', $data['hub_id'] ?? 0)->where('is_active', true)->first();
                $this->ensure((bool) $hub && ! empty($data['confirmed']), 'Chọn hub đang bật và xác nhận đã đối chiếu sách thật.');
                $updates += ['status' => 'ACTIVE', 'applied_at' => now(), 'hub_id' => $hub->id, 'holder_id' => null, 'handover_campus' => null, 'handover_opens_at' => null, 'handover_closes_at' => null, 'is_lendable' => true];
                if ($book->contributor_id) {
                    DB::table('point_transactions')->insert([
                        'user_id' => $book->contributor_id, 'semester_id' => $semester->id, 'book_id' => $id,
                        'event_key' => 'contribution:'.$id, 'amount' => config('stc.contribution_points'),
                        'description' => 'Đóng góp được tiếp nhận', 'created_at' => now(),
                    ]);
                    DB::table('semesters')->where('id', $semester->id)->increment('revision');
                }
            } elseif ($action === 'receive') {
                $this->ensure($book->status === 'ACTIVE' && (bool) $book->holder_id, 'Cuốn sách phải đang do sinh viên giữ.');
                $this->ensure(! DB::table('reservations')->where('book_id', $id)->where('status', 'ACTIVE')->exists(), 'Xử lý lịch nhận hiệu lực trước khi nhập kho.');
                $hub = DB::table('hubs')->where('id', $data['hub_id'] ?? 0)->where('is_active', true)->first();
                $this->ensure((bool) $hub && ! empty($data['confirmed']), 'Chọn hub đang bật và xác nhận sách thực tế đã về.');
                $updates += ['hub_id' => $hub->id, 'holder_id' => null, 'handover_campus' => null, 'handover_opens_at' => null, 'handover_closes_at' => null, 'is_lendable' => true];
            } elseif ($action === 'archive') {
                $this->ensure(! $book->holder_id && ! DB::table('reservations')->where('book_id', $id)->where('status', 'ACTIVE')->exists(), 'Thu hồi sách và xử lý lịch nhận trước khi ngừng lưu thông.');
                $updates += ['status' => 'ARCHIVED', 'is_lendable' => false];
            } else {
                abort(404);
            }
            DB::table('books')->where('id', $id)->update($updates);
            $this->event($id, match ($action) {
                'approve' => 'Đã duyệt, chờ dán QR', 'reject' => 'Từ chối: '.$data['reason'],
                'apply' => 'Đã đối chiếu sách thật và dán QR tại '.$hub->name,
                'receive' => 'Đã nhập kho tại '.$hub->name.'; không cộng hoặc hoàn point',
                default => 'Ngừng lưu thông'.(! empty($data['reason']) ? ': '.$data['reason'] : ''),
            });
        }, 3);
    }

    /** @return array{holder_name: ?string, holder_contact: ?string, hub_name: ?string, hub_contact: ?string} */
    public static function pickupDetails(object $book): array
    {
        return ['holder_name' => $book->holder_name, 'holder_contact' => $book->holder_contact, 'hub_name' => $book->hub_name, 'hub_contact' => $book->hub_contact];
    }

    public function cancel(int $id, string $reason, bool $stopLending, string $category = 'request'): void
    {
        DB::transaction(function () use ($id, $reason, $stopLending, $category) {
            $this->semester(true);
            $this->expire();
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->firstOrFail();
            $this->ensure($reservation->status === 'ACTIVE', 'Lịch này không còn hiệu lực.');
            $book = DB::table('books')->leftJoin('users as holder', 'books.holder_id', '=', 'holder.id')->leftJoin('hubs', 'books.hub_id', '=', 'hubs.id')
                ->where('books.id', $reservation->book_id)->select('holder.name as holder_name', 'holder.contact as holder_contact', 'hubs.name as hub_name', 'hubs.contact as hub_contact')->firstOrFail();
            DB::table('reservations')->where('id', $id)->update([
                'status' => 'CANCELLED', 'cancellation_reason' => $reason, 'cancellation_category' => $category,
                'cancelled_by' => Auth::id(), 'cancelled_at' => now(), 'updated_at' => now(),
                'pickup_details' => $reservation->pickup_details ?? json_encode(self::pickupDetails($book), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            if ($stopLending) {
                DB::table('books')->where('id', $reservation->book_id)->update(['is_lendable' => false, 'updated_at' => now()]);
            }
            $this->event($reservation->book_id, 'Hủy lịch #'.$id.': '.$reason.($stopLending ? '; tạm khóa cho mượn' : ''));
        }, 3);
    }

    public function balances(int $semesterId): Builder
    {
        $points = DB::table('point_transactions')->where('semester_id', $semesterId)->groupBy('user_id')
            ->selectRaw('user_id, SUM(amount) AS balance');

        return DB::table('users')->leftJoinSub($points, 'points', 'users.id', '=', 'points.user_id')
            ->where('users.role', 'student')->select('users.*')->selectRaw('COALESCE(points.balance, 0) AS balance');
    }

    public function closeSemester(string $code, bool $confirmed): void
    {
        DB::transaction(function () use ($code, $confirmed) {
            $semester = $this->semester(true);
            $this->expire();
            $this->ensure($confirmed, 'Cần xác nhận bắt đầu kỳ mới.');
            $this->ensure(! DB::table('reservations')->where('status', 'ACTIVE')->exists(), 'Cần xử lý hết lịch nhận hiệu lực trước khi chốt kỳ.');
            $hasPoints = $this->balances($semester->id)->where('points.balance', '>', 0)->exists();
            $export = DB::table('semester_exports')->where('semester_id', $semester->id)->where('revision', $semester->revision)->whereNotNull('path')->latest('id')->first();
            $this->ensure(! $hasPoints || (bool) ($export && Storage::disk()->exists($export->path)), 'Xuất Excel thành công với số liệu mới nhất trước khi chốt kỳ.');
            $this->ensure(! DB::table('semesters')->where('code', $code)->exists(), 'Mã kỳ mới đã tồn tại.');
            DB::table('semesters')->where('id', $semester->id)->update(['is_active' => false, 'updated_at' => now()]);
            DB::table('semesters')->insert(['code' => $code, 'ratio' => $semester->ratio, 'is_active' => true, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
    }
}
