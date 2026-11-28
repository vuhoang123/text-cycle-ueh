<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BookImages;
use App\Services\Circulation;
use Carbon\CarbonImmutable;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AdminController extends Controller
{
    public function __construct(private Circulation $circulation) {}

    private function page(string $view, array $data = []): View
    {
        return view('admin.'.$view, $data + ['semester' => $this->circulation->semester(), 'demo' => config('stc.demo_data')]);
    }

    public function books(Request $request): View
    {
        $input = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:PENDING,REJECTED,APPROVED_AWAITING_QR,ACTIVE,ARCHIVED', 'qr' => 'nullable|in:missing,generated,applied']);
        $books = DB::table('books')->leftJoin('users as contributor', 'books.contributor_id', '=', 'contributor.id')
            ->leftJoin('users as holder', 'books.holder_id', '=', 'holder.id')->leftJoin('hubs', 'books.hub_id', '=', 'hubs.id')
            ->select('books.*', 'contributor.name as contributor_name', 'holder.name as holder_name', 'hubs.name as hub_name')
            ->when($input['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->whereRaw('LOWER(books.title) LIKE ?', ['%'.mb_strtolower($term).'%'])->orWhereRaw('LOWER(books.code) LIKE ?', ['%'.mb_strtolower($term).'%'])->orWhereRaw('LOWER(books.author) LIKE ?', ['%'.mb_strtolower($term).'%'])))
            ->when($input['status'] ?? null, fn ($q, $status) => $q->where('books.status', $status))
            ->when(($input['qr'] ?? null) === 'missing', fn ($q) => $q->whereNull('books.qr_token'))
            ->when(($input['qr'] ?? null) === 'generated', fn ($q) => $q->whereNotNull('books.qr_token')->whereNull('books.applied_at'))
            ->when(($input['qr'] ?? null) === 'applied', fn ($q) => $q->whereNotNull('books.applied_at'))
            ->orderByDesc('books.id')->paginate(12)->withQueryString();

        return $this->page('books', ['books' => $books, 'counts' => DB::table('books')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'), 'students' => User::sortByGivenName(User::where('role', 'student')->get())]);
    }

    public function book(int $id): View
    {
        return $this->page('book', [
            'book' => DB::table('books')->where('id', $id)->firstOrFail(),
            'students' => User::sortByGivenName(User::where('role', 'student')->get()),
            'hubs' => DB::table('hubs')->where('is_active', true)->get(),
            'events' => DB::table('book_events')->leftJoin('users', 'book_events.actor_id', '=', 'users.id')->where('book_id', $id)->select('book_events.*', 'users.name as actor')->orderByDesc('book_events.id')->get(),
        ]);
    }

    public function saveBook(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'title' => 'required|string|max:255', 'author' => 'nullable|string|max:255', 'publisher' => 'nullable|string|max:255',
            'year' => 'nullable|integer|min:1450|max:'.(date('Y') + 1), 'isbn' => 'nullable|string|max:30',
            'condition' => ['required', Rule::in(['Tốt', 'Có ghi chú', 'Có hư hỏng'])], 'description' => 'nullable|string|max:2000',
            'contributor_id' => ['nullable', Rule::exists('users', 'id')->where('role', 'student')],
            'cover' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120', 'copyright' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ] + BookImages::rules());
        unset($data['condition_photos'], $data['condition_photo'], $data['remove_condition_photos']);
        $paths = [];
        try {
            foreach (['cover', 'copyright'] as $kind) {
                unset($data[$kind]);
                if ($request->hasFile($kind)) {
                    $data[$kind.'_path'] = $paths[] = $request->file($kind)->store('books');
                }
            }
            $id = DB::transaction(function () use ($id, $data, $request, &$paths) {
                $this->circulation->semester(true);
                if ($id) {
                    $book = DB::table('books')->where('id', $id)->lockForUpdate()->firstOrFail();
                    if ($book->applied_at) {
                        unset($data['contributor_id']);
                    }
                    if ($book->status === 'REJECTED') {
                        $data['status'] = 'PENDING';
                        $data['rejection_reason'] = null;
                    }
                    $data += BookImages::changes($request, $book, $paths);
                    DB::table('books')->where('id', $id)->update($data + ['updated_at' => now()]);
                } else {
                    $id = DB::table('books')->insertGetId($data + BookImages::changes($request, null, $paths) + ['code' => 'BK-'.Str::upper(Str::random(8)), 'created_at' => now(), 'updated_at' => now()]);
                }
                $this->circulation->event($id, 'Cập nhật hồ sơ sách');

                return $id;
            }, 3);
        } catch (Throwable $error) {
            Storage::disk()->delete($paths);
            throw $error;
        }

        return $request->expectsJson() ? response()->json(['message' => 'Đã lưu hồ sơ sách.', 'data' => ['id' => $id]]) : redirect()->route('admin.book', $id)->with('status', 'Đã lưu hồ sơ sách. Chưa tự duyệt hoặc cộng point.');
    }

    public function bookAction(Request $request, int $id, string $action): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['reason' => [Rule::requiredIf($action === 'archive' && ! $request->expectsJson()), 'nullable', 'string', 'max:1000'], 'hub_id' => 'nullable|integer|exists:hubs,id', 'confirmed' => 'nullable|accepted']);
        $this->circulation->bookAction($id, $action, $data);

        return $request->expectsJson() ? response()->json(['message' => 'Đã cập nhật sách.']) : back()->with('status', 'Đã cập nhật sách.');
    }

    public function image(Request $request, int $id, string $kind): StreamedResponse
    {
        $request->validate(['photo' => 'nullable|string|regex:/^[a-f0-9]{64}$/']);
        abort_unless(in_array($kind, ['cover', 'copyright', 'condition']), 404);
        $book = DB::table('books')->where('id', $id)->firstOrFail();
        $path = $kind === 'condition' ? BookImages::path($book, $request->query('photo')) : $book->{$kind.'_path'};
        abort_unless($path && Storage::disk()->exists($path), 404);

        return Storage::disk()->response($path, headers: ['X-Content-Type-Options' => 'nosniff']);
    }

    public function generateQr(Request $request, int $id): RedirectResponse|JsonResponse
    {
        DB::transaction(function () use ($id) {
            $book = DB::table('books')->where('id', $id)->lockForUpdate()->firstOrFail();
            $this->circulation->ensure(in_array($book->status, ['APPROVED_AWAITING_QR', 'ACTIVE']), 'Cần duyệt sách trước khi tạo QR.');
            if (! $book->qr_token) {
                DB::table('books')->where('id', $id)->update(['qr_token' => Str::uuid()->toString(), 'updated_at' => now()]);
                $this->circulation->event($id, 'Đã tạo mã QR; chưa xác nhận dán');
            }
        }, 3);

        return $request->expectsJson() ? response()->json(['message' => 'Đã tạo QR. Chưa xác nhận dán.']) : redirect()->route('admin.print', $id);
    }

    public function printQr(int $id): View
    {
        $book = DB::table('books')->where('id', $id)->firstOrFail();
        abort_unless($book->qr_token, 404);
        $svg = (new SvgWriter)->write(new QrCode(data: 'STC:'.$book->qr_token))->getString();

        return $this->page('print', compact('book', 'svg'));
    }

    public function students(Request $request): View
    {
        $request->validate(['q' => 'nullable|string|max:100']);
        $students = $this->circulation->balances($this->circulation->semester()->id)
            ->selectSub(DB::table('books')->selectRaw('COUNT(*)')->whereColumn('holder_id', 'users.id'), 'holding')
            ->when($request->q, fn ($q, $term) => $q->where(fn ($q) => $q->whereRaw('LOWER(users.name) LIKE ?', ['%'.mb_strtolower($term).'%'])->orWhere('student_code', 'like', '%'.$term.'%')))
            ->get();
        // ponytail: demo sorts in memory; use an indexed Vietnamese given-name column when the student roster grows.
        $ordered = User::sortByGivenName($students);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $students = new LengthAwarePaginator($ordered->forPage($page, 12)->values(), $ordered->count(), 12, $page, ['path' => $request->url(), 'query' => $request->query()]);
        $ids = collect($students->items())->pluck('id');
        $holding = DB::table('books')->select('books.*')->selectSub(DB::table('reservations')->select('updated_at')
            ->whereColumn('book_id', 'books.id')->whereColumn('user_id', 'books.holder_id')->where('status', 'COMPLETED')->orderByDesc('id')->limit(1), 'received_at')
            ->whereIn('holder_id', $ids)->get()->groupBy('holder_id');
        $contributions = DB::table('books')->whereIn('contributor_id', $ids)->orderByDesc('id')->get()->groupBy('contributor_id');
        $ledger = DB::table('point_transactions')->whereIn('user_id', $ids)->orderByDesc('id')->get()->groupBy('user_id');

        return $this->page('students', compact('students', 'holding', 'contributions', 'ledger'));
    }

    public function saveStudent(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        if ($id) {
            User::where('role', 'student')->findOrFail($id);
        }
        $request->merge(['email' => mb_strtolower(trim((string) $request->email))]);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'student_code' => ['required', 'regex:/^[0-9]{6,20}$/', Rule::unique('users')->ignore($id)],
            'email' => ['required', 'email:rfc', 'max:254', Rule::unique('users')->ignore($id)], 'contact' => 'nullable|string|max:255', 'is_active' => 'required|boolean',
        ]);
        DB::transaction(function () use ($id, $data, &$paths) {
            $semester = $this->circulation->semester(true);
            $this->circulation->expire();
            if ($id && ! $data['is_active']) {
                $this->circulation->ensure(! DB::table('books')->where('holder_id', $id)->exists() && ! DB::table('reservations')->where('user_id', $id)->where('status', 'ACTIVE')->exists(), 'Thu hồi sách và xử lý lịch nhận trước khi ngừng tài khoản.');
            }
            if ($id) {
                DB::table('users')->where('id', $id)->where('role', 'student')->update($data + ['updated_at' => now()]);
                if (! $data['is_active']) {
                    User::findOrFail($id)->tokens()->delete();
                }
            } else {
                DB::table('users')->insert($data + ['role' => 'student', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('semesters')->where('id', $semester->id)->increment('revision');
        }, 3);

        return $request->expectsJson() ? response()->json(['message' => 'Đã lưu sinh viên. Point do hệ thống tính từ lịch sử giao dịch.']) : back()->with('status', 'Đã lưu sinh viên. Point do hệ thống tính từ lịch sử giao dịch.');
    }

    public function hubs(Request $request): View
    {
        $input = $request->validate(['q' => 'nullable|string|max:100']);

        return $this->page('hubs', ['hubs' => DB::table('hubs')
            ->when($input['q'] ?? null, fn (Builder $query, string $term) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($term).'%']))
            ->orderBy('id')->get()]);
    }

    public function saveHub(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255', 'campus' => 'required|string|max:100', 'address' => 'required|string|max:255',
            'location' => 'required|string|max:255', 'contact' => 'required|string|max:255',
            'opens_at' => 'required|date_format:H:i', 'closes_at' => 'required|date_format:H:i|after:opens_at', 'is_active' => 'required|boolean',
        ]);
        DB::transaction(function () use ($id, $data, &$paths) {
            $this->circulation->semester(true);
            $this->circulation->expire();
            if ($id) {
                $hub = DB::table('hubs')->where('id', $id)->lockForUpdate()->firstOrFail();
                if (! $data['is_active'] || $data['opens_at'] !== $hub->opens_at || $data['closes_at'] !== $hub->closes_at || $data['address'] !== $hub->address || $data['location'] !== $hub->location || $data['campus'] !== $hub->campus) {
                    $this->circulation->ensure(! DB::table('reservations')->join('books', 'reservations.book_id', '=', 'books.id')->where('books.hub_id', $id)->where('reservations.status', 'ACTIVE')->exists(), 'Hub có lịch hiệu lực. Xử lý lịch trước khi tắt hoặc đổi nơi/giờ nhận.');
                }
                DB::table('hubs')->where('id', $id)->update($data + ['updated_at' => now()]);
            } else {
                DB::table('hubs')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
            }
        }, 3);

        return $request->expectsJson() ? response()->json(['message' => 'Đã lưu hub.']) : back()->with('status', 'Đã lưu hub.');
    }

    public function reservations(Request $request): View
    {
        $input = $request->validate([
            'q' => 'nullable|string|max:100', 'status' => 'nullable|in:ACTIVE,COMPLETED,CANCELLED,EXPIRED',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'location' => 'nullable|string|max:255',
        ]);
        $this->circulation->expire();
        $baseQuery = DB::table('reservations')->join('books', 'reservations.book_id', '=', 'books.id')->join('users', 'reservations.user_id', '=', 'users.id')
            ->leftJoin('users as holder', 'books.holder_id', '=', 'holder.id')->leftJoin('hubs', 'books.hub_id', '=', 'hubs.id')
            ->leftJoin('users as canceller', 'reservations.cancelled_by', '=', 'canceller.id')
            ->select('reservations.*', 'books.code', 'books.title', 'books.author', 'books.cover_path', 'users.name', 'users.student_code', 'users.contact',
                'holder.name as holder_name', 'holder.contact as holder_contact', 'hubs.name as hub_name', 'hubs.contact as hub_contact',
                'canceller.name as cancelled_by_name', 'canceller.role as cancelled_by_role');
        $query = (clone $baseQuery)
            ->when($input['status'] ?? null, fn ($q, $value) => $q->where('reservations.status', $value))
            ->when($input['q'] ?? null, fn ($q, $value) => $q->where(fn ($q) => $q->whereRaw('LOWER(books.title) LIKE ?', ['%'.mb_strtolower($value).'%'])->orWhereRaw('LOWER(books.code) LIKE ?', ['%'.mb_strtolower($value).'%'])))
            ->when($input['location'] ?? null, fn ($q, $value) => $q->where('reservations.pickup_location', $value))
            ->when($input['from'] ?? null, fn ($q, $value) => $q->where('reservations.starts_at', '>=', CarbonImmutable::parse($value, 'Asia/Ho_Chi_Minh')->startOfDay()->utc()))
            ->when($input['to'] ?? null, fn ($q, $value) => $q->where('reservations.starts_at', '<', CarbonImmutable::parse($value, 'Asia/Ho_Chi_Minh')->addDay()->startOfDay()->utc()));
        $counts = (clone $query)->select('reservations.status')->selectRaw('COUNT(*) AS total')->groupBy('reservations.status')->pluck('total', 'status');
        $reservations = $query->orderByDesc('reservations.id')->paginate(12)->withQueryString();
        $details = collect($reservations->items());
        $selected = session('open_reservation');
        if (! $selected && preg_match('/^cancel-([1-9][0-9]*)$/', (string) old('_dialog'), $matches)) {
            $selected = $matches[1];
        }
        if ($selected) {
            $selectedReservation = (clone $baseQuery)->where('reservations.id', $selected)->first();
            if ($selectedReservation && ! $details->contains('id', $selected)) {
                $details = $details->push($selectedReservation);
            }
        }
        $legacyEvents = DB::table('book_events')->leftJoin('users', 'book_events.actor_id', '=', 'users.id')
            ->whereIn('book_events.book_id', $details->where('status', 'CANCELLED')->whereNull('cancelled_at')->pluck('book_id'))
            ->where('book_events.description', 'like', 'Hủy lịch #%')
            ->select('book_events.*', 'users.name as actor_name', 'users.role as actor_role')->orderByDesc('book_events.id')->get();
        $details->each(function (object $reservation) use ($legacyEvents): void {
            $reservation->pickup = $reservation->pickup_details ? json_decode($reservation->pickup_details, true, flags: JSON_THROW_ON_ERROR) : ($reservation->status === 'ACTIVE' ? Circulation::pickupDetails($reservation) : []);
            if ($reservation->status === 'CANCELLED' && ! $reservation->cancelled_at) {
                $event = $legacyEvents->first(fn (object $event): bool => (int) $event->book_id === (int) $reservation->book_id && Str::startsWith($event->description, 'Hủy lịch #'.$reservation->id.': '));
                $reservation->cancelled_at = $event?->created_at;
                $reservation->cancelled_by_name = $event?->actor_name;
                $reservation->cancelled_by_role = $event?->actor_role;
            }
        });
        $locations = DB::table('reservations')->distinct()->orderBy('pickup_location')->pluck('pickup_location');

        return $this->page('reservations', compact('reservations', 'details', 'locations', 'counts'));
    }

    public function cancelReservation(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['category' => 'required|in:request,hub_closed,book_unavailable,unreachable,other', 'reason' => 'required|string|max:1000']);
        $stop = in_array($data['category'], ['hub_closed', 'book_unavailable']);
        $this->circulation->cancel($id, $data['reason'], $stop, $data['category']);

        $message = $stop ? 'Đã hủy lịch và tạm khóa cuốn này khỏi nhận đặt mới. Không trừ point.' : 'Đã hủy lịch, không trừ point. Điều kiện nhận đặt được kiểm tra lại.';

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('status', $message)->with('open_reservation', $id);
    }

    public function points(): View
    {
        $semester = $this->circulation->semester();
        $this->circulation->expire();

        return $this->page('points', [
            'rows' => $this->circulation->balances($semester->id)->where('points.balance', '>', 0)->orderBy('users.student_code')->get(),
            'exports' => DB::table('semester_exports')->join('semesters', 'semester_exports.semester_id', '=', 'semesters.id')->select('semester_exports.*', 'semesters.code')->latest('id')->limit(8)->get(),
            'activeReservations' => DB::table('reservations')->where('status', 'ACTIVE')->count(),
        ]);
    }

    public function ratio(Request $request): RedirectResponse
    {
        $data = $request->validate(['ratio' => 'required|numeric|min:0|max:9999|decimal:0,4']);
        DB::transaction(function () use ($data) {
            $semester = $this->circulation->semester(true);
            DB::table('semesters')->where('id', $semester->id)->update(['ratio' => $data['ratio'], 'ratio_confirmed_at' => now(), 'revision' => $semester->revision + 1, 'updated_at' => now()]);
        }, 3);

        return back()->with('status', 'Đã xác nhận tỷ lệ R. Có thể xuất Excel với số liệu hiện tại.');
    }

    public function export(): RedirectResponse|StreamedResponse
    {
        $snapshot = DB::transaction(function () {
            $semester = $this->circulation->semester(true);
            $this->circulation->ensure((bool) $semester->ratio_confirmed_at, 'Xác nhận tỷ lệ R trước khi xuất Excel.');
            $rows = $this->circulation->balances($semester->id)->where('points.balance', '>', 0)->orderBy('users.student_code')->get()
                ->map(fn ($user, $index) => [$index + 1, $user->student_code, $user->name, $user->email, $semester->code, (int) $user->balance, (float) $semester->ratio, round($user->balance * (float) $semester->ratio, 2)])->all();
            $id = DB::table('semester_exports')->insertGetId(['semester_id' => $semester->id, 'revision' => $semester->revision, 'ratio' => $semester->ratio, 'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return compact('id', 'rows');
        }, 3);
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Point cuối kỳ');
        $sheet->fromArray(['STT', 'MSSV', 'Họ tên', 'Email', 'Học kỳ', 'Point còn lại', 'Tỷ lệ R', 'ĐRL quy đổi'], null, 'A1');
        foreach ($snapshot['rows'] as $index => $row) {
            foreach ($row as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $index + 2], $value ?? '', in_array($column, [0, 5, 6, 7]) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (range('A', 'H') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $path = 'exports/point-'.$snapshot['id'].'.xlsx';
        $stream = null;
        try {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new \RuntimeException('Cannot create the export stream.');
            }
            (new Xlsx($spreadsheet))->save($stream);
            rewind($stream);
            if (! Storage::disk()->put($path, $stream)) {
                throw new \RuntimeException('Cannot store the export.');
            }
            DB::table('semester_exports')->where('id', $snapshot['id'])->update(['path' => $path]);
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['action' => 'Không thể tạo file bản chốt. Vui lòng thử lại; kỳ hiện tại vẫn được giữ nguyên.']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $spreadsheet->disconnectWorksheets();
        }

        return $this->download($snapshot['id']);
    }

    public function download(int $id): StreamedResponse
    {
        $export = DB::table('semester_exports')->where('id', $id)->firstOrFail();
        abort_unless($export->path && Storage::disk()->exists($export->path), 404);

        return Storage::disk()->download($export->path, 'smart-text-cycle-point-'.$id.'.xlsx');
    }

    public function close(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|string|max:60|unique:semesters,code', 'confirmed' => 'required|accepted']);
        $this->circulation->closeSemester($data['code'], (bool) $data['confirmed']);

        return back()->with('status', 'Đã bắt đầu kỳ mới. Point kỳ mới bằng 0; sách, người giữ và lịch sử được giữ nguyên.');
    }
}
