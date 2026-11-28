<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stc.demo_data' => true, 'stc.admin_email' => 'admin@mail.com', 'stc.admin_password' => 'admin-test-password']);
        Cache::flush();
        Storage::fake('local');
        $this->seed();
        $this->admin = User::where('email', 'admin@mail.com')->firstOrFail();
    }

    public function test_guest_and_student_cannot_access_admin(): void
    {
        $this->get(route('admin.books'))->assertRedirect(route('login'));
        $this->actingAs(User::where('role', 'student')->first())->get(route('admin.books'))->assertForbidden();
    }

    public function test_admin_logs_in_with_password_without_mail_and_logs_out(): void
    {
        Mail::fake();
        $this->get(route('login'))->assertOk()->assertSee('Mật khẩu')->assertDontSee('Mã OTP');

        $this->post(route('login.store'), ['email' => 'ADMIN@MAIL.COM', 'password' => 'admin-test-password'])
            ->assertRedirect(route('admin.books'));

        $this->assertAuthenticatedAs($this->admin);
        $this->assertTrue(Hash::check('admin-test-password', $this->admin->password));
        Mail::assertNothingSent();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get(route('admin.books'))->assertRedirect(route('login'));
    }

    public function test_invalid_login_keeps_only_email_and_does_not_authenticate(): void
    {
        $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu không đúng, hoặc tài khoản không có quyền truy cập.'])
            ->assertSessionHas('_old_input.email', $this->admin->email)
            ->assertSessionMissing('_old_input.password');

        $this->assertGuest();
    }

    public function test_login_requires_valid_email_and_password(): void
    {
        $this->post(route('login.store'), [])->assertSessionHasErrors(['email', 'password']);
        $this->post(route('login.store'), ['email' => 'invalid', 'password' => 'anything'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_unknown_and_student_accounts_cannot_log_in_to_admin(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'password' => 'admin-test-password']);
        foreach (['unknown@mail.com', $student->email] as $email) {
            $this->post(route('login.store'), ['email' => $email, 'password' => 'admin-test-password'])
                ->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu không đúng, hoặc tài khoản không có quyền truy cập.']);
            $this->assertGuest();
        }
    }

    public function test_login_is_limited_after_five_failures_and_recovers_after_one_minute(): void
    {
        $this->freezeTime();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        }
        $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password'])
            ->assertSessionHasErrors(['email' => 'Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau 60 giây.']);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password'])->assertRedirect(route('admin.books'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_disabled_admin_cannot_log_in_or_access_pages(): void
    {
        $this->admin->forceFill(['is_active' => false])->save();

        $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password'])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->actingAs($this->admin)->get(route('admin.books'))->assertForbidden();
    }

    public function test_admin_without_password_cannot_log_in(): void
    {
        $this->admin->forceFill(['password' => null])->save();

        $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password'])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_seeding_does_not_replace_an_existing_admin_password(): void
    {
        $hash = $this->admin->password;
        config(['stc.admin_password' => 'another-admin-password']);

        $this->seed();

        $this->assertSame($hash, $this->admin->fresh()->password);
    }

    public function test_admin_otp_endpoints_are_unavailable(): void
    {
        $this->post('/login/code', ['email' => $this->admin->email])->assertNotFound();
        $this->post('/login/verify', ['code' => '123456'])->assertNotFound();
        $this->assertGuest();
    }

    public function test_session_endpoint_requires_authentication(): void
    {
        $this->getJson(route('auth.me'))->assertUnauthorized();
    }

    #[TestWith(['admin'])]
    #[TestWith(['student'])]
    public function test_session_returns_server_role_without_credentials(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);

        $this->actingAs($user)->getJson(route('auth.me'))->assertOk()->assertExactJson([
            'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $role],
        ]);
    }

    #[TestWith(['admin', false])]
    #[TestWith(['student', false])]
    #[TestWith(['unsupported', true])]
    public function test_session_rejects_disabled_accounts_and_unknown_roles(string $role, bool $isActive): void
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => $isActive]);

        $this->actingAs($user)->getJson(route('auth.me'))->assertForbidden();
    }

    public function test_json_login_returns_server_role_and_logout_ends_session(): void
    {
        $this->postJson(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password', 'role' => 'student'])
            ->assertOk()->assertExactJson([
                'data' => ['id' => $this->admin->id, 'name' => $this->admin->name, 'email' => $this->admin->email, 'role' => 'admin'],
            ]);

        $this->postJson(route('logout'))->assertNoContent();
        $this->assertGuest();
        $this->getJson(route('auth.me'))->assertUnauthorized();
    }

    public function test_student_cannot_claim_admin_role_when_logging_in(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'password' => 'student-test-password']);

        $this->postJson(route('login.store'), ['email' => $student->email, 'password' => 'student-test-password', 'role' => 'admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('users', ['id' => $student->id, 'role' => 'student']);
    }

    public function test_json_login_reports_rate_limit_without_authenticating(): void
    {
        $this->freezeTime();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('login.store'), ['email' => $this->admin->email, 'password' => 'wrong-password'])->assertUnprocessable();
        }

        $this->postJson(route('login.store'), ['email' => $this->admin->email, 'password' => 'admin-test-password'])->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_student_management_cannot_promote_role_from_payload(): void
    {
        $student = User::where('role', 'student')->firstOrFail();

        $this->actingAs($this->admin)->put(route('admin.students.update', $student->id), [
            'name' => $student->name, 'email' => $student->email, 'student_code' => $student->student_code,
            'is_active' => true, 'role' => 'admin',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['id' => $student->id, 'role' => 'student']);
    }

    public function test_all_admin_screens_render(): void
    {
        $this->actingAs($this->admin);
        foreach (['books', 'students', 'hubs', 'reservations', 'points'] as $page) {
            $this->get(route('admin.'.$page))->assertOk();
        }
        $this->get(route('admin.book', 5))->assertOk();
        $this->get(route('admin.print', 4))->assertOk()->assertSee('<svg', false);
    }

    /** @param array<int, int> $expectedIds */
    #[TestWith(['missing', '', [12, 7, 6, 5]])]
    #[TestWith(['generated', '', [4]])]
    #[TestWith(['applied', '', [11, 10, 9, 8, 3, 2, 1]])]
    #[TestWith(['missing', 'APPROVED_AWAITING_QR', [12]])]
    public function test_books_filter_qr_state_and_moderation_status(string $qr, string $status, array $expectedIds): void
    {
        $this->actingAs($this->admin)->get(route('admin.books', compact('qr', 'status')))
            ->assertOk()->assertViewHas('books', fn ($books) => $books->pluck('id')->all() === $expectedIds);
    }

    #[TestWith(['gReGoRy', 2])]
    #[TestWith(['bk-000012', 12])]
    public function test_books_search_author_and_code_without_case_sensitivity(string $query, int $expectedId): void
    {
        $this->actingAs($this->admin)->get(route('admin.books', ['q' => $query]))
            ->assertOk()->assertViewHas('books', fn ($books) => $books->pluck('id')->all() === [$expectedId]);
    }

    public function test_reservation_date_range_uses_inclusive_vietnamese_calendar_days(): void
    {
        $this->freezeTime();
        DB::table('reservations')->update(['starts_at' => '2026-12-01 00:00:00', 'expires_at' => '2026-12-03 00:00:00']);
        DB::table('reservations')->where('id', 1)->update(['starts_at' => '2026-11-26 17:00:00']);
        DB::table('reservations')->where('id', 2)->update(['starts_at' => '2026-11-27 16:59:59']);
        DB::table('reservations')->where('id', 3)->update(['starts_at' => '2026-11-27 17:00:00']);

        $this->actingAs($this->admin)->get(route('admin.reservations', ['from' => '2026-11-27', 'to' => '2026-11-27']))
            ->assertOk()->assertViewHas('reservations', fn ($reservations) => $reservations->pluck('id')->all() === [2, 1]);
        $this->get(route('admin.reservations', ['to' => '2026-11-27']))
            ->assertOk()->assertViewHas('reservations', fn ($reservations) => $reservations->pluck('id')->all() === [2, 1]);
    }

    public function test_reservations_filter_saved_pickup_location_after_book_moves(): void
    {
        DB::table('reservations')->where('id', 1)->update(['pickup_location' => 'Hub lịch sử']);
        DB::table('books')->where('id', 2)->update(['hub_id' => 2]);

        $this->actingAs($this->admin)->get(route('admin.reservations', ['location' => 'Hub lịch sử']))
            ->assertOk()->assertViewHas('reservations', fn ($reservations) => $reservations->pluck('id')->all() === [1])
            ->assertViewHas('locations', fn ($locations) => $locations->contains('Hub lịch sử'));
    }

    public function test_invalid_book_and_reservation_filters_are_rejected(): void
    {
        $this->actingAs($this->admin)->get(route('admin.books', ['qr' => 'invalid']))->assertSessionHasErrors('qr');
        $this->get(route('admin.reservations', ['from' => '2026-11-28', 'to' => '2026-11-27']))->assertSessionHasErrors('to');
        $this->get(route('admin.reservations', ['from' => 'invalid']))->assertSessionHasErrors('from');
    }

    public function test_approval_and_qr_generation_do_not_award_points(): void
    {
        $this->actingAs($this->admin)->post(route('admin.books.action', [5, 'approve']), ['confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('books', ['id' => 5, 'status' => 'APPROVED_AWAITING_QR', 'applied_at' => null]);
        $this->post(route('admin.books.qr', 5))->assertRedirect(route('admin.print', 5));
        $this->assertDatabaseMissing('point_transactions', ['event_key' => 'contribution:5']);
    }

    public function test_missing_photos_block_approval(): void
    {
        DB::table('books')->where('id', 5)->update(['copyright_path' => null]);
        $this->actingAs($this->admin)->post(route('admin.books.action', [5, 'approve']), ['confirmed' => '1'])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('books', ['id' => 5, 'status' => 'PENDING']);
    }

    public function test_applied_retry_awards_exactly_once(): void
    {
        $this->actingAs($this->admin);
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('admin.books.action', [4, 'apply']), ['hub_id' => 1, 'confirmed' => '1'])->assertSessionHasNoErrors();
        }
        $this->assertSame(1, DB::table('point_transactions')->where('event_key', 'contribution:4')->count());
        $this->assertDatabaseHas('point_transactions', ['event_key' => 'contribution:4', 'amount' => 10]);
        $this->assertDatabaseHas('books', ['id' => 4, 'status' => 'ACTIVE', 'hub_id' => 1, 'holder_id' => null]);
    }

    public function test_receiving_at_hub_does_not_award_or_refund_points(): void
    {
        $count = DB::table('point_transactions')->count();
        $this->actingAs($this->admin)->post(route('admin.books.action', [2, 'receive']), ['hub_id' => 1, 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('books', ['id' => 2, 'holder_id' => null, 'hub_id' => 1]);
        $this->assertSame($count, DB::table('point_transactions')->count());
    }

    public function test_hub_closed_cancellation_blocks_new_lending_and_keeps_points(): void
    {
        $reservation = DB::table('reservations')->where('status', 'ACTIVE')->first();
        $sum = DB::table('point_transactions')->sum('amount');
        $this->actingAs($this->admin)->post(route('admin.reservations.cancel', $reservation->id), ['category' => 'hub_closed', 'reason' => 'Hub nghỉ đột xuất'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'CANCELLED', 'cancellation_category' => 'hub_closed', 'cancelled_by' => $this->admin->id]);
        $cancelled = DB::table('reservations')->find($reservation->id);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertNotEmpty(json_decode($cancelled->pickup_details, true)['hub_name']);
        $this->assertDatabaseHas('books', ['id' => $reservation->book_id, 'is_lendable' => false]);
        $this->assertEquals($sum, DB::table('point_transactions')->sum('amount'));
        $this->get(route('admin.reservations', ['status' => 'ACTIVE']))->assertOk()
            ->assertSee('reservation-'.$reservation->id, false)->assertSee('Chi tiết lịch')
            ->assertSee('Hub nghỉ đột xuất')->assertSee('Chưa gửi');
        DB::table('reservations')->where('id', $reservation->id)->update(['cancelled_by' => null, 'cancelled_at' => null]);
        $this->get(route('admin.reservations'))->assertOk()->assertViewHas('details', fn ($details) => $details->firstWhere('id', $reservation->id)->cancelled_by_name === $this->admin->name && $details->firstWhere('id', $reservation->id)->cancelled_at !== null);
    }

    public function test_expiration_is_checked_without_scheduler(): void
    {
        $this->travel(3)->days();
        $this->actingAs($this->admin)->get(route('admin.reservations'))->assertOk();
        $this->assertSame(0, DB::table('reservations')->where('status', 'ACTIVE')->count());
    }

    public function test_account_holding_books_cannot_be_disabled(): void
    {
        $student = User::findOrFail(DB::table('books')->whereNotNull('holder_id')->value('holder_id'));
        $this->actingAs($this->admin)->put(route('admin.students.update', $student->id), ['name' => $student->name, 'email' => $student->email, 'student_code' => $student->student_code, 'is_active' => 0])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('users', ['id' => $student->id, 'is_active' => true]);
    }

    public function test_hub_with_live_reservations_cannot_be_disabled(): void
    {
        $hub = (array) DB::table('hubs')->where('id', 1)->first();
        $hub['is_active'] = 0;
        $this->actingAs($this->admin)->put(route('admin.hubs.update', 1), $hub)->assertSessionHasErrors('action');
        $this->assertDatabaseHas('hubs', ['id' => 1, 'is_active' => true]);
    }

    public function test_xlsx_preserves_student_code_and_treats_names_as_text(): void
    {
        $student = User::where('role', 'student')->first();
        DB::table('users')->where('id', $student->id)->update(['name' => '=1+1', 'student_code' => '00123456789']);
        $this->actingAs($this->admin)->post(route('admin.points.ratio'), ['ratio' => '1.5'])->assertSessionHasNoErrors();
        $this->post(route('admin.points.export'))->assertSessionHasNoErrors();
        $export = DB::table('semester_exports')->latest('id')->first();
        $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
        $this->assertSame('00123456789', $sheet->getCell('B2')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('C2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C2')->getDataType());
        $this->get(route('admin.points.download', $export->id))->assertOk();
    }

    public function test_close_requires_latest_export_and_preserves_book_holders_and_history(): void
    {
        $this->actingAs($this->admin);
        DB::table('reservations')->where('status', 'ACTIVE')->update(['status' => 'CANCELLED']);
        $payload = ['code' => 'HK2-2026-2027', 'confirmed' => 1];
        $this->post(route('admin.points.close'), $payload)->assertSessionHasErrors('action');
        $this->post(route('admin.points.ratio'), ['ratio' => '1.5'])->assertSessionHasNoErrors();
        $this->post(route('admin.points.export'))->assertSessionHasNoErrors();
        $this->post(route('admin.points.ratio'), ['ratio' => '0.2'])->assertSessionHasNoErrors();
        $this->post(route('admin.points.close'), $payload)->assertSessionHasErrors('action');
        $this->post(route('admin.points.export'))->assertSessionHasNoErrors();
        $transactions = DB::table('point_transactions')->count();
        $holders = DB::table('books')->pluck('holder_id', 'id')->all();
        $this->post(route('admin.points.close'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('semesters', ['code' => $payload['code'], 'is_active' => true]);
        $this->assertSame($transactions, DB::table('point_transactions')->count());
        $this->assertSame($holders, DB::table('books')->pluck('holder_id', 'id')->all());
        $newId = DB::table('semesters')->where('is_active', true)->value('id');
        $this->assertEquals(0, DB::table('point_transactions')->where('semester_id', $newId)->sum('amount'));
        $this->post(route('admin.points.export'))->assertSessionHasErrors('action');
    }

    public function test_export_requires_ratio_confirmation_before_creating_a_snapshot(): void
    {
        $this->actingAs($this->admin)->post(route('admin.points.export'))
            ->assertSessionHasErrors(['action' => 'Xác nhận tỷ lệ R trước khi xuất Excel.']);

        $this->assertDatabaseCount('semester_exports', 0);
        $this->post(route('admin.points.ratio'), ['ratio' => '1.5'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('semesters', ['is_active' => true, 'ratio' => '1.5']);
        $this->post(route('admin.points.export'))->assertDownload();
        $this->assertDatabaseCount('semester_exports', 1);
    }

    public function test_empty_semester_can_export_a_header_only_snapshot_after_ratio_confirmation(): void
    {
        DB::table('point_transactions')->delete();
        $this->actingAs($this->admin)->post(route('admin.points.ratio'), ['ratio' => '1.5'])->assertSessionHasNoErrors();

        $this->post(route('admin.points.export'))->assertSessionHasNoErrors();

        $export = DB::table('semester_exports')->first();
        $this->assertSame([], json_decode($export->rows, true));
        $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
        $this->assertSame('STT', $sheet->getCell('A1')->getValue());
        $this->assertSame(1, $sheet->getHighestDataRow());
    }

    public function test_failed_export_keeps_semester_open_and_cannot_be_used_to_close_it(): void
    {
        Exceptions::fake();
        DB::table('reservations')->where('status', 'ACTIVE')->update(['status' => 'CANCELLED']);
        $this->actingAs($this->admin)->post(route('admin.points.ratio'), ['ratio' => '1.5'])->assertSessionHasNoErrors();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->withNoArgs()->andReturn($disk);
        $disk->shouldReceive('put')->once()->withArgs(fn (string $path, mixed $contents): bool => str_starts_with($path, 'exports/point-') && is_resource($contents))->andThrow(new \RuntimeException('Storage unavailable'));

        $this->post(route('admin.points.export'))->assertSessionHasErrors('action');

        Exceptions::assertReported(\RuntimeException::class);
        $this->assertDatabaseHas('semester_exports', ['path' => null]);
        $this->post(route('admin.points.close'), ['code' => 'HK2-FAILED-EXPORT', 'confirmed' => 1])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('semesters', ['code' => 'HK1-2026-2027', 'is_active' => true]);
        $this->assertDatabaseMissing('semesters', ['code' => 'HK2-FAILED-EXPORT']);
    }

    public function test_empty_semester_can_close_without_export(): void
    {
        DB::table('reservations')->where('status', 'ACTIVE')->update(['status' => 'CANCELLED']);
        DB::table('point_transactions')->delete();
        $this->actingAs($this->admin)->post(route('admin.points.close'), ['code' => 'HK2-EMPTY', 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('semesters', ['code' => 'HK2-EMPTY', 'is_active' => true]);
    }
}
