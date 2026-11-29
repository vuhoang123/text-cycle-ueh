<?php

namespace App\Http\Controllers;

use App\Http\Resources\BookResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\BookImages;
use App\Services\Circulation;
use Carbon\CarbonImmutable;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class MobileController extends Controller
{
    public function __construct(private Circulation $circulation) {}

    private function viewer(Request $request): ?User
    {
        $user = $request->user('sanctum');
        if ($request->bearerToken()) {
            abort_unless($user, 401);
        }
        if ($user) {
            abort_unless($user->is_active && in_array($user->role, ['admin', 'student'], true), 403);
        }

        return $user;
    }

    private function student(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->role === 'student', 403);

        return $user;
    }

    private function bookQuery(): Builder
    {
        return DB::table('books')
            ->leftJoin('users as holder', 'books.holder_id', '=', 'holder.id')
            ->leftJoin('users as contributor', 'books.contributor_id', '=', 'contributor.id')
            ->leftJoin('hubs', 'books.hub_id', '=', 'hubs.id')
            ->leftJoin('reservations as held', function ($join): void {
                $join->on('held.book_id', '=', 'books.id')->where('held.status', 'ACTIVE')->where('held.expires_at', '>', now());
            })
            ->select('books.*', 'holder.name as holder_name', 'holder.contact as holder_contact', 'holder.is_active as holder_active',
                'contributor.name as contributor_name', 'contributor.student_code as contributor_code',
                'hubs.name as hub_name', 'hubs.campus as hub_campus', 'hubs.address as hub_address', 'hubs.location as hub_location',
                'hubs.contact as hub_contact', 'hubs.is_active as hub_active', 'hubs.opens_at as hub_opens_at', 'hubs.closes_at as hub_closes_at',
                'held.id as reservation_id', 'held.user_id as reserved_user_id', 'held.expires_at as reserved_until')
            ->selectSub(DB::table('reservations')->select('updated_at')->whereColumn('book_id', 'books.id')
                ->whereColumn('user_id', 'books.holder_id')->where('status', 'COMPLETED')->orderByDesc('id')->limit(1), 'holder_received_at');
    }

    public function books(Request $request): AnonymousResourceCollection
    {
        $viewer = $this->viewer($request);
        $admin = $viewer?->role === 'admin' && $request->routeIs('api.admin.books');
        $input = $request->validate([
            'q' => 'nullable|string|max:100', 'campus' => 'nullable|string|max:255',
            'location' => 'nullable|in:hub,student', 'qr' => 'nullable|in:missing,generated,applied',
            'status' => 'nullable|in:PENDING,REJECTED,APPROVED_AWAITING_QR,ACTIVE,ARCHIVED',
        ]);
        $this->circulation->expire();
        $query = $this->bookQuery();
        if (! $admin) {
            $query->where('books.status', 'ACTIVE')->whereNotNull('books.applied_at')->where('books.is_lendable', true)
                ->where(function (Builder $query): void {
                    $query->where(fn (Builder $query) => $query->whereNull('books.holder_id')->where('hubs.is_active', true))
                        ->orWhere(fn (Builder $query) => $query->whereNotNull('books.holder_id')->where('holder.is_active', true)->whereNotNull('books.handover_campus'));
                });
        } else {
            $query->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('books.status', $status))
                ->when(($input['qr'] ?? '') === 'missing', fn (Builder $query) => $query->whereNull('books.qr_token'))
                ->when(($input['qr'] ?? '') === 'generated', fn (Builder $query) => $query->whereNotNull('books.qr_token')->whereNull('books.applied_at'))
                ->when(($input['qr'] ?? '') === 'applied', fn (Builder $query) => $query->whereNotNull('books.applied_at'));
        }
        $query->when($input['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
            ->whereRaw('LOWER(books.title) LIKE ?', ['%'.mb_strtolower($term).'%'])
            ->orWhereRaw('LOWER(books.code) LIKE ?', ['%'.mb_strtolower($term).'%'])
            ->orWhereRaw('LOWER(books.author) LIKE ?', ['%'.mb_strtolower($term).'%'])))
            ->when(($input['location'] ?? '') === 'hub', fn (Builder $query) => $query->whereNull('books.holder_id'))
            ->when(($input['location'] ?? '') === 'student', fn (Builder $query) => $query->whereNotNull('books.holder_id'))
            ->when($input['campus'] ?? null, fn (Builder $query, string $campus) => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('books.holder_id')->where('hubs.campus', $campus))
                ->orWhere(fn (Builder $query) => $query->whereNotNull('books.holder_id')->where('books.handover_campus', $campus))));

        return BookResource::collection($query->orderByDesc('books.id')->paginate(12)->withQueryString());
    }

    public function book(Request $request, int $id): BookResource
    {
        $viewer = $this->viewer($request);
        $this->circulation->expire();
        $book = $this->bookQuery()->where('books.id', $id)->firstOrFail();
        abort_unless(Circulation::isAvailable($book) || $viewer?->role === 'admin'
            || ($viewer && in_array($viewer->id, [$book->contributor_id, $book->holder_id], true)), 404);

        return new BookResource($book);
    }

    public function image(Request $request, int $id, string $kind): StreamedResponse
    {
        abort_unless($request->hasValidSignature() && in_array($kind, ['cover', 'copyright', 'condition'], true), 403);
        $book = DB::table('books')->where('id', $id)->firstOrFail();
        $path = $kind === 'condition' ? BookImages::path($book, $request->query('photo')) : $book->{$kind.'_path'};
        abort_unless($path && Storage::disk()->exists($path), 404);

        return Storage::disk()->response($path, headers: ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300']);
    }

    public function locations(): JsonResponse
    {
        return response()->json(['data' => [
            'campuses' => config('stc.campuses'),
            'hubs' => DB::table('hubs')->where('is_active', true)->orderBy('name')->get(),
        ]]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $this->student($request);
        $this->circulation->expire();
        $semester = $this->circulation->semester();

        return response()->json(['data' => [
            'user' => new UserResource($user), 'student_code' => $user->student_code, 'contact' => $user->contact,
            'semester' => ['id' => $semester->id, 'code' => $semester->code, 'ratio' => (float) $semester->ratio, 'ratio_confirmed' => (bool) $semester->ratio_confirmed_at],
            'balance' => (int) $this->circulation->balances($semester->id)->where('users.id', $user->id)->firstOrFail()->balance,
            'holding' => BookResource::collection($this->bookQuery()->where('books.holder_id', $user->id)->where('books.status', 'ACTIVE')->orderByDesc('books.id')->get()),
            'contributions' => BookResource::collection($this->bookQuery()->where('books.contributor_id', $user->id)->orderByDesc('books.id')->get()),
            'reservations' => DB::table('reservations')->join('books', 'reservations.book_id', '=', 'books.id')->where('reservations.user_id', $user->id)
                ->select('reservations.*', 'books.title', 'books.code')->orderByDesc('reservations.id')->get(),
            'incoming' => DB::table('reservations')->join('books', 'reservations.book_id', '=', 'books.id')->join('users', 'reservations.user_id', '=', 'users.id')
                ->where('books.holder_id', $user->id)->where('reservations.status', 'ACTIVE')
                ->select('reservations.id', 'reservations.starts_at', 'reservations.ends_at', 'books.title', 'users.name', 'users.contact')->get(),
            'ledger' => DB::table('point_transactions')->leftJoin('books', 'point_transactions.book_id', '=', 'books.id')
                ->where('point_transactions.user_id', $user->id)->where('point_transactions.semester_id', $semester->id)
                ->select('point_transactions.id', 'point_transactions.amount', 'point_transactions.description', 'point_transactions.created_at', 'books.title')
                ->orderByDesc('point_transactions.id')->get(),
        ]]);
    }

    public function contribute(Request $request, ?int $id = null): BookResource
    {
        $user = $this->student($request);
        $data = $request->validate([
            'title' => 'required|string|max:255', 'condition' => ['required', Rule::in(['Tốt', 'Có ghi chú', 'Có hư hỏng'])],
            'description' => 'nullable|string|max:2000', 'author' => 'nullable|string|max:255', 'publisher' => 'nullable|string|max:255',
            'year' => 'nullable|integer|min:1450|max:'.(date('Y') + 1), 'isbn' => 'nullable|string|max:30', 'consent' => 'required|accepted',
            'cover' => ($id ? 'nullable' : 'required').'|image|mimes:jpg,jpeg,png,webp|max:5120',
            'copyright' => ($id ? 'nullable' : 'required').'|image|mimes:jpg,jpeg,png,webp|max:5120',
        ] + BookImages::rules());
        unset($data['consent'], $data['cover'], $data['copyright'], $data['condition_photo'], $data['condition_photos'], $data['remove_condition_photos']);
        $paths = [];
        try {
            foreach (['cover' => 'cover_path', 'copyright' => 'copyright_path'] as $field => $column) {
                if ($request->hasFile($field)) {
                    $path = $request->file($field)->store('books');
                    if (! $path) {
                        throw new RuntimeException('Không lưu được ảnh. Vui lòng thử lại.');
                    }
                    $data[$column] = $paths[] = $path;
                }
            }
            $id = DB::transaction(function () use ($id, $user, $data, $request, &$paths): int {
                $this->circulation->semester(true);
                if ($id) {
                    $book = DB::table('books')->where('id', $id)->where('contributor_id', $user->id)->lockForUpdate()->firstOrFail();
                    $this->circulation->ensure(in_array($book->status, ['PENDING', 'REJECTED'], true), 'Chỉ sửa hồ sơ đang chờ duyệt hoặc bị từ chối.');
                    $data += BookImages::changes($request, $book, $paths);
                    DB::table('books')->where('id', $id)->update($data + ['status' => 'PENDING', 'rejection_reason' => null, 'updated_at' => now()]);
                } else {
                    $id = DB::table('books')->insertGetId($data + BookImages::changes($request, null, $paths) + [
                        'code' => 'BK-'.Str::upper(Str::random(8)), 'contributor_id' => $user->id, 'status' => 'PENDING',
                        'is_lendable' => false, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $this->circulation->event($id, 'Sinh viên gửi hồ sơ đóng góp; chờ kiểm duyệt');

                return $id;
            }, 3);
        } catch (Throwable $error) {
            Storage::disk()->delete($paths);
            throw $error;
        }

        return new BookResource($this->bookQuery()->where('books.id', $id)->firstOrFail());
    }

    public function reserve(Request $request, int $id): JsonResponse
    {
        $user = $this->student($request);
        $dateRule = ['required', 'string', 'max:35', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/'];
        $input = $request->validate(['starts_at' => [...$dateRule, 'after:now'], 'ends_at' => [...$dateRule, 'after:starts_at']]);
        $start = CarbonImmutable::parse($input['starts_at'])->utc();
        $end = CarbonImmutable::parse($input['ends_at'])->utc();
        $localStart = $start->timezone('Asia/Ho_Chi_Minh');
        $localEnd = $end->timezone('Asia/Ho_Chi_Minh');
        $this->circulation->ensure($localStart->isSameDay($localEnd), 'Khoảng giờ nhận phải cùng một ngày theo giờ Việt Nam.');
        $reservationId = DB::transaction(function () use ($user, $id, $start, $end, $localStart, $localEnd): int {
            $semester = $this->circulation->semester(true);
            $this->circulation->expire();
            DB::table('books')->where('id', $id)->lockForUpdate()->firstOrFail();
            $book = $this->bookQuery()->where('books.id', $id)->firstOrFail();
            $this->circulation->ensure(Circulation::isAvailable($book) && (int) $book->holder_id !== $user->id, 'Cuốn này hiện chưa sẵn sàng để bạn đặt lịch.');
            $this->circulation->ensure(! $book->reservation_id, 'Sách đã có lịch nhận hiệu lực.');
            $balance = (int) $this->circulation->balances($semester->id)->where('users.id', $user->id)->firstOrFail()->balance;
            $this->circulation->ensure($balance >= 1, 'Bạn cần ít nhất 1 point để đặt lịch nhận sách.');
            $opensAt = $book->holder_id ? $book->handover_opens_at : $book->hub_opens_at;
            $closesAt = $book->holder_id ? $book->handover_closes_at : $book->hub_closes_at;
            $this->circulation->ensure((bool) ($opensAt && $closesAt), 'Nơi nhận chưa cập nhật khung giờ nhận sách.');
            $this->circulation->ensure($localStart->format('H:i:s.u') >= $opensAt.':00.000000' && $localEnd->format('H:i:s.u') <= $closesAt.':00.000000', 'Khoảng giờ hẹn phải nằm trong giờ nhận sách: '.$opensAt.'–'.$closesAt.' hằng ngày (giờ Việt Nam).');

            return DB::table('reservations')->insertGetId([
                'book_id' => $id, 'user_id' => $user->id, 'semester_id' => $semester->id, 'starts_at' => $start, 'ends_at' => $end,
                'expires_at' => $end->addMinutes(30), 'cost' => 1, 'pickup_location' => $book->holder_id ? $book->handover_campus : $book->hub_name,
                'pickup_details' => json_encode(Circulation::pickupDetails($book), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return response()->json(['data' => DB::table('reservations')->where('id', $reservationId)->first()], 201);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $user = $this->student($request);
        DB::table('reservations')->where('id', $id)->where('user_id', $user->id)->firstOrFail();
        $this->circulation->cancel($id, 'Người đặt hủy lịch nhận', false);

        return response()->json(['message' => 'Đã hủy lịch. Không trừ point.']);
    }

    public function lending(Request $request, int $id): JsonResponse
    {
        $user = $this->student($request);
        $input = $request->validate([
            'available' => 'required|boolean', 'campus' => ['nullable', 'required_if:available,1,true', Rule::in(config('stc.campuses'))],
            'contact' => 'nullable|required_if:available,1,true|string|max:255',
            'handover_opens_at' => 'nullable|required_if:available,1,true|date_format:H:i',
            'handover_closes_at' => 'nullable|required_if:available,1,true|date_format:H:i|after:handover_opens_at',
        ]);
        DB::transaction(function () use ($id, $user, $input): void {
            $this->circulation->semester(true);
            $this->circulation->expire();
            $book = DB::table('books')->where('id', $id)->where('holder_id', $user->id)->lockForUpdate()->firstOrFail();
            $this->circulation->ensure($book->status === 'ACTIVE' && (bool) $book->applied_at, 'Cuốn này chưa được tiếp nhận.');
            $this->circulation->ensure(! DB::table('reservations')->where('book_id', $id)->where('status', 'ACTIVE')->exists(), 'Sách đang có lịch nhận. Xử lý lịch trước khi đổi nơi, đổi giờ hoặc tắt cho mượn.');
            if ($input['available']) {
                DB::table('users')->where('id', $user->id)->update(['contact' => $input['contact'], 'updated_at' => now()]);
            }
            DB::table('books')->where('id', $id)->update([
                'is_lendable' => $input['available'], 'handover_campus' => $input['available'] ? $input['campus'] : null, 'updated_at' => now(),
                'handover_opens_at' => $input['available'] ? $input['handover_opens_at'] : $book->handover_opens_at,
                'handover_closes_at' => $input['available'] ? $input['handover_closes_at'] : $book->handover_closes_at,
            ]);
            $this->circulation->event($id, $input['available'] ? 'Người giữ mở cho mượn tiếp' : 'Người giữ tắt cho mượn tiếp');
        }, 3);

        return response()->json(['message' => 'Đã cập nhật trạng thái cho mượn.']);
    }

    private function scannedBook(string $code): object
    {
        $book = $this->bookQuery()->when(str_starts_with($code, 'STC:'),
            fn (Builder $query) => $query->where('books.qr_token', substr($code, 4)),
            fn (Builder $query) => $query->whereRaw('LOWER(books.code) = ?', [mb_strtolower($code)]))->first();
        abort_unless($book, 404, 'Không tìm thấy sách theo mã này. Kiểm tra mã trên tem và thử lại.');

        return $book;
    }

    public function preview(Request $request): JsonResponse
    {
        $user = $this->student($request);
        $input = $request->validate(['code' => 'required|string|max:100']);
        $this->circulation->expire();
        $balance = (int) $this->circulation->balances($this->circulation->semester()->id)->where('users.id', $user->id)->firstOrFail()->balance;
        try {
            $book = $this->scannedBook(trim($input['code']));
        } catch (NotFoundHttpException) {
            return response()->json(['message' => 'Mã này không có trong hệ thống. Hãy quét mã dán trên cuốn sách.', 'error_code' => 'unknown_code', 'balance' => $balance], 404);
        }
        $ownReservation = DB::table('reservations')->where('user_id', $user->id)->where('book_id', $book->id)->orderByDesc('id')->first();
        $errorCode = match (true) {
            ! Circulation::isAvailable($book) => 'unavailable',
            $book->reservation_id && (int) $book->reserved_user_id !== $user->id => 'reserved_other',
            $ownReservation && in_array($ownReservation->status, ['EXPIRED', 'CANCELLED']) => 'expired',
            ! $book->reservation_id || (int) $book->reserved_user_id !== $user->id => 'wrong_book',
            default => null,
        };
        if ($errorCode) {
            $messages = [
                'unavailable' => 'Cuốn này chưa được xác nhận bằng QR hoặc đang ngừng cho mượn.',
                'reserved_other' => 'Sách đang được giữ chỗ cho người khác. Bạn chưa thể nhận cuốn này.',
                'expired' => 'Lịch nhận của bạn đã hết hạn hoặc bị hủy. Có thể đặt lại nếu sách còn khả dụng.',
                'wrong_book' => 'Cần quét đúng cuốn sách trong lịch nhận còn hiệu lực của bạn.',
            ];

            return response()->json(['message' => $messages[$errorCode], 'error_code' => $errorCode, 'balance' => $balance], 422);
        }
        $reservation = DB::table('reservations')->where('id', $book->reservation_id)->firstOrFail();

        return response()->json(['data' => [
            'book' => new BookResource($book), 'reservation' => $reservation, 'balance' => $balance,
            'balance_after' => $balance - $reservation->cost, 'can_confirm' => $balance >= $reservation->cost,
        ]]);
    }

    public function receive(Request $request, int $id): JsonResponse
    {
        $user = $this->student($request);
        $input = $request->validate(['code' => 'required|string|max:100', 'confirmed' => 'required|accepted']);
        $alreadyReceived = DB::transaction(function () use ($user, $id, $input): bool {
            $semester = $this->circulation->semester(true);
            $this->circulation->expire();
            $reservation = DB::table('reservations')->where('id', $id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            DB::table('books')->where('id', $reservation->book_id)->lockForUpdate()->firstOrFail();
            $book = $this->bookQuery()->where('books.id', $reservation->book_id)->firstOrFail();
            $code = trim($input['code']);
            $this->circulation->ensure(strcasecmp($book->code, $code) === 0 || ($book->qr_token && hash_equals('STC:'.$book->qr_token, $code)), 'Mã đã quét không khớp cuốn trong lịch.');
            if ($reservation->status === 'COMPLETED') {
                $this->circulation->ensure(DB::table('point_transactions')->where('event_key', 'receipt:'.$id)->exists(), 'Chưa xác định kết quả. Vui lòng kiểm tra lịch sử.');

                return true;
            }
            $this->circulation->ensure($reservation->status === 'ACTIVE' && (int) $reservation->semester_id === (int) $semester->id, 'Lịch đã hết hạn, bị hủy hoặc thuộc kỳ đã đóng.');
            $this->circulation->ensure(Circulation::isAvailable($book) && (int) $book->reserved_user_id === $user->id, 'Sách chưa sẵn sàng bàn giao.');
            $balance = (int) $this->circulation->balances($semester->id)->where('users.id', $user->id)->firstOrFail()->balance;
            $this->circulation->ensure($balance >= $reservation->cost, 'Bạn không đủ point để nhận sách.');
            DB::table('point_transactions')->insert([
                'user_id' => $user->id, 'semester_id' => $semester->id, 'book_id' => $book->id, 'event_key' => 'receipt:'.$id,
                'amount' => -$reservation->cost, 'description' => 'Nhận mượn sách thành công', 'created_at' => now(),
            ]);
            DB::table('books')->where('id', $book->id)->update(['holder_id' => $user->id, 'hub_id' => null, 'handover_campus' => null, 'handover_opens_at' => null, 'handover_closes_at' => null, 'is_lendable' => false, 'updated_at' => now()]);
            DB::table('reservations')->where('id', $id)->update(['status' => 'COMPLETED', 'updated_at' => now()]);
            DB::table('semesters')->where('id', $semester->id)->increment('revision');
            $this->circulation->event($book->id, 'Đã bàn giao theo lịch #'.$id.'; trừ '.$reservation->cost.' point');

            return false;
        }, 3);

        return response()->json(['data' => ['reservation_id' => $id, 'already_received' => $alreadyReceived], 'message' => 'Đã xác nhận nhận sách.']);
    }

    public function adminData(Request $request, string $section): JsonResponse
    {
        $input = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:ACTIVE,COMPLETED,CANCELLED,EXPIRED']);
        $this->circulation->expire();
        if ($section === 'students') {
            $semester = $this->circulation->semester();
            $rows = $this->circulation->balances($semester->id)
                ->selectSub(DB::table('books')->selectRaw('COUNT(*)')->whereColumn('books.holder_id', 'users.id'), 'holding_count')
                ->when($input['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query->whereRaw('LOWER(users.name) LIKE ?', ['%'.mb_strtolower($term).'%'])->orWhere('student_code', 'like', '%'.$term.'%')))
                ->get();
            $rows = User::sortByGivenName($rows)->map(fn (object $student): array => [
                'id' => $student->id, 'name' => $student->name, 'email' => $student->email, 'student_code' => $student->student_code,
                'contact' => $student->contact, 'is_active' => (bool) $student->is_active, 'balance' => (int) $student->balance, 'holding_count' => (int) $student->holding_count,
            ]);
        } elseif ($section === 'hubs') {
            $rows = DB::table('hubs')->when($input['q'] ?? null, fn (Builder $query, string $term) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($term).'%']))->orderBy('name')->get();
        } else {
            abort_unless($section === 'reservations', 404);
            $rows = DB::table('reservations')->join('books', 'reservations.book_id', '=', 'books.id')->join('users', 'reservations.user_id', '=', 'users.id')
                ->select('reservations.*', 'books.title', 'books.code', 'users.name', 'users.student_code', 'users.contact')
                ->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('reservations.status', $status))
                ->when($input['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query->whereRaw('LOWER(books.title) LIKE ?', ['%'.mb_strtolower($term).'%'])->orWhere('books.code', 'like', '%'.$term.'%')))
                ->orderByDesc('reservations.id')->get();
        }

        return response()->json(['data' => $rows]);
    }

    public function qr(int $id): JsonResponse
    {
        $book = DB::table('books')->where('id', $id)->whereNotNull('qr_token')->firstOrFail();

        return response()->json(['data' => ['code' => $book->code, 'image' => (new PngWriter)->write(new QrCode(data: 'STC:'.$book->qr_token))->getDataUri()]]);
    }

    public function lookup(Request $request): BookResource
    {
        $input = $request->validate(['code' => 'required|string|max:100']);

        return new BookResource($this->scannedBook(trim($input['code'])));
    }

    public function studentDetails(int $id): JsonResponse
    {
        $user = User::where('role', 'student')->findOrFail($id);

        return response()->json(['data' => [
            'user' => new UserResource($user),
            'holding' => BookResource::collection($this->bookQuery()->where('books.holder_id', $id)->get()),
            'contributions' => BookResource::collection($this->bookQuery()->where('books.contributor_id', $id)->get()),
            'ledger' => DB::table('point_transactions')->where('user_id', $id)->orderByDesc('id')->get(),
        ]]);
    }
}
