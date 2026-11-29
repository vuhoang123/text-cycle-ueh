<?php

namespace Tests\Feature;

use App\Mail\LoginCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stc.demo_data' => true, 'stc.admin_password' => 'test-password']);
        Cache::flush();
        Mail::fake();
        Storage::fake('local');
        $this->seed();
        $this->student = User::where('email', 'student1@st.ueh.edu.vn')->firstOrFail();
    }

    private function bearer(User $user): string
    {
        Auth::forgetGuards();

        return $user->createToken('test', ['mobile'])->plainTextToken;
    }

    private function availableBook(): object
    {
        return DB::table('books')->where('code', 'BK-000008')->firstOrFail();
    }

    private function reserve(): int
    {
        $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(10, 0);

        return $this->withToken($this->bearer($this->student))->postJson('/api/v1/books/'.$this->availableBook()->id.'/reservations', [
            'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String(),
        ])->assertCreated()->json('data.id');
    }

    public function test_otp_is_hashed_bound_to_challenge_and_consumed_once_without_role_input(): void
    {
        $this->app->instance('env', 'production');
        $response = $this->postJson('/api/v1/auth/otp', ['email' => strtoupper($this->student->email)])->assertOk();
        $response->assertJsonMissingPath('code');
        $code = Mail::sent(LoginCode::class)->sole()->code;
        $this->assertTrue(Hash::check($code, DB::table('login_codes')->value('code_hash')));
        $input = ['email' => $this->student->email, 'code' => $code, 'challenge' => $response->json('challenge'), 'role' => 'admin'];
        $this->postJson('/api/v1/auth/verify', array_replace($input, ['challenge' => str_repeat('x', 48)]))->assertUnprocessable();
        $login = $this->postJson('/api/v1/auth/verify', $input)->assertOk()->assertJsonPath('data.user.role', 'student')->assertJsonMissingPath('data.user.password');
        $this->postJson('/api/v1/auth/verify', $input)->assertUnprocessable();
        $token = $login->json('data.token');
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id', $this->student->id);
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_otp_expiry_attempt_limit_and_send_limit(): void
    {
        $this->freezeTime();
        $challenge = $this->postJson('/api/v1/auth/otp', ['email' => $this->student->email])->assertOk()->json('challenge');
        $this->postJson('/api/v1/auth/otp', ['email' => $this->student->email])->assertStatus(429);
        $code = Mail::sent(LoginCode::class)->sole()->code;
        $input = ['email' => $this->student->email, 'code' => $code, 'challenge' => $challenge];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/verify', array_replace($input, ['code' => '000000']))->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/verify', $input)->assertUnprocessable();
        DB::table('login_codes')->update(['attempts' => 0]);
        $this->travel(5)->minutes();
        $this->postJson('/api/v1/auth/verify', $input)->assertUnprocessable();
    }

    public function test_local_otp_is_123456_without_mail_and_still_requires_challenge_and_single_use(): void
    {
        $this->app->instance('env', 'local');
        $input = ['email' => $this->student->email, 'code' => '123456'];
        $this->postJson('/api/v1/auth/verify', $input + ['challenge' => str_repeat('x', 48)])->assertUnprocessable();

        $response = $this->postJson('/api/v1/auth/otp', ['email' => $this->student->email])->assertOk();
        $input['challenge'] = $response->json('challenge');
        $this->assertTrue(Hash::check('123456', DB::table('login_codes')->where('user_id', $this->student->id)->value('code_hash')));
        $this->postJson('/api/v1/auth/verify', array_replace($input, ['code' => '654321']))->assertUnprocessable();
        $this->postJson('/api/v1/auth/verify', $input)->assertOk()->assertJsonPath('data.user.role', 'student');
        $this->postJson('/api/v1/auth/verify', $input)->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_local_fixed_otp_cannot_authenticate_unknown_admin_or_inactive_student(): void
    {
        $this->app->instance('env', 'local');
        $this->student->forceFill(['is_active' => false])->save();

        foreach (['unknown@example.com', 'admin@mail.com', $this->student->email] as $email) {
            $challenge = $this->postJson('/api/v1/auth/otp', ['email' => $email])->assertOk()->json('challenge');
            $this->postJson('/api/v1/auth/verify', ['email' => $email, 'code' => '123456', 'challenge' => $challenge])->assertUnprocessable();
        }

        $this->assertDatabaseCount('login_codes', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        Mail::assertNothingSent();
    }

    public function test_unknown_and_admin_emails_receive_generic_otp_response_without_mail(): void
    {
        foreach (['unknown@example.com', 'admin@mail.com'] as $email) {
            $this->postJson('/api/v1/auth/otp', ['email' => $email])->assertOk()->assertJsonMissingPath('code');
        }
        Mail::assertNothingSent();
    }

    public function test_admin_password_and_bearer_authorization_and_disabled_token_revocation(): void
    {
        $this->postJson('/api/v1/auth/admin-login', ['email' => 'admin@mail.com', 'password' => 'wrong'])->assertUnprocessable();
        $token = $this->postJson('/api/v1/auth/admin-login', ['email' => 'admin@mail.com', 'password' => 'test-password'])
            ->assertOk()->assertJsonPath('data.user.role', 'admin')->json('data.token');
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/students')->assertOk()->assertJsonMissingPath('data.0.password');
        $this->withToken($token)->getJson('/api/v1/profile')->assertForbidden();
        $studentToken = $this->bearer($this->student);
        $this->withToken($studentToken)->getJson('/api/v1/admin/books')->assertForbidden();
        $this->student->forceFill(['is_active' => false])->save();
        Auth::forgetGuards();
        $this->withToken($studentToken)->getJson('/api/v1/profile')->assertForbidden();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $this->student->id]);
    }

    public function test_catalog_hides_unapplied_books_and_private_data_and_images_require_signature(): void
    {
        $books = $this->getJson('/api/v1/books')->assertOk()->json('data');
        $this->assertNotEmpty($books);
        foreach ($books as $book) {
            $this->assertSame('ACTIVE', $book['status']);
            $this->assertSame('applied', $book['qr_state']);
            $this->assertNull($book['contributor']);
            $this->assertNull($book['location']['contact']);
            $this->assertArrayNotHasKey('qr_token', $book);
        }
        $pending = DB::table('books')->where('status', 'PENDING')->value('id');
        $this->getJson('/api/v1/books/'.$pending)->assertNotFound();
        $this->get('/api/v1/books/'.$books[0]['id'].'/images/cover')->assertForbidden();
        $this->get($books[0]['images']['cover'])->assertOk();
        $this->travel(16)->minutes();
        $this->get($books[0]['images']['cover'])->assertForbidden();
    }

    public function test_contribution_requires_both_photos_and_only_owner_can_edit_without_points(): void
    {
        $this->withToken($this->bearer($this->student));
        $input = ['title' => 'Sách mới', 'condition' => 'Tốt', 'consent' => true];
        $this->postJson('/api/v1/contributions', $input)->assertUnprocessable()->assertJsonValidationErrors(['cover', 'copyright']);
        $count = DB::table('point_transactions')->count();
        $response = $this->postJson('/api/v1/contributions', $input + [
            'cover' => UploadedFile::fake()->image('cover.jpg'), 'copyright' => UploadedFile::fake()->image('copyright.jpg'), 'role' => 'admin',
        ])->assertOk()->assertJsonPath('data.status', 'PENDING');
        $id = $response->json('data.id');
        $this->assertDatabaseHas('books', ['id' => $id, 'contributor_id' => $this->student->id, 'holder_id' => null, 'is_lendable' => false]);
        $this->assertDatabaseCount('point_transactions', $count);
        $this->postJson('/api/v1/contributions/'.$id, array_replace($input, ['title' => 'Đã sửa']))->assertOk()->assertJsonPath('data.title', 'Đã sửa');
        $other = User::factory()->create(['role' => 'student']);
        $this->withToken($this->bearer($other))->postJson('/api/v1/contributions/'.$id, $input)->assertNotFound();
    }

    public function test_booking_clashes_and_cancel_do_not_deduct_points(): void
    {
        $count = DB::table('point_transactions')->count();
        $id = $this->reserve();
        $book = $this->availableBook();
        $pickup = DB::table('reservations')->where('id', $id)->value('pickup_details');
        $this->assertSame(DB::table('hubs')->where('id', $book->hub_id)->value('contact'), json_decode($pickup, true)['hub_contact']);
        DB::table('hubs')->where('id', $book->hub_id)->update(['contact' => 'Liên hệ mới']);
        $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(10, 0);
        $input = ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()];
        $this->postJson('/api/v1/books/'.$book->id.'/reservations', $input)->assertUnprocessable();
        $other = User::where('email', 'student6@st.ueh.edu.vn')->firstOrFail();
        $this->withToken($this->bearer($other))->postJson('/api/v1/books/'.$book->id.'/reservations', $input)->assertUnprocessable();
        $this->postJson('/api/v1/reservations/'.$id.'/cancel')->assertNotFound();
        $this->withToken($this->bearer($this->student))->postJson('/api/v1/reservations/'.$id.'/cancel')->assertOk();
        $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => 'CANCELLED', 'cancellation_category' => 'request', 'cancelled_by' => $this->student->id]);
        $this->assertSame($pickup, DB::table('reservations')->where('id', $id)->value('pickup_details'));
        $this->assertDatabaseCount('point_transactions', $count);
    }

    public function test_student_can_book_multiple_books_and_manage_each_reservation_independently(): void
    {
        $count = DB::table('point_transactions')->count();
        $firstId = $this->reserve();
        $secondBook = DB::table('books')->where('code', 'BK-000010')->firstOrFail();
        $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(10, 0);
        $input = ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()];
        $secondId = $this->postJson('/api/v1/books/'.$secondBook->id.'/reservations', $input)->assertCreated()->json('data.id');

        $this->assertSame(2, DB::table('reservations')->where('user_id', $this->student->id)->where('status', 'ACTIVE')->count());
        $this->assertDatabaseCount('point_transactions', $count);
        $reservations = $this->getJson('/api/v1/profile')->assertOk()->json('data.reservations');
        $this->assertContains($firstId, array_column($reservations, 'id'));
        $this->assertContains($secondId, array_column($reservations, 'id'));
        $this->postJson('/api/v1/books/'.$secondBook->id.'/reservations', $input)->assertUnprocessable();
        $this->postJson('/api/v1/receipts/preview', ['code' => $this->availableBook()->code])->assertOk()->assertJsonPath('data.reservation.id', $firstId);
        $this->postJson('/api/v1/receipts/preview', ['code' => $secondBook->code])->assertOk()->assertJsonPath('data.reservation.id', $secondId);

        $this->postJson('/api/v1/reservations/'.$firstId.'/cancel')->assertOk();
        $this->assertDatabaseHas('reservations', ['id' => $firstId, 'status' => 'CANCELLED']);
        $this->assertDatabaseHas('reservations', ['id' => $secondId, 'status' => 'ACTIVE']);
        $this->assertDatabaseCount('point_transactions', $count);
        for ($retry = 0; $retry < 2; $retry++) {
            $this->postJson('/api/v1/receipts/'.$secondId.'/confirm', ['code' => $secondBook->code, 'confirmed' => true])
                ->assertOk()->assertJsonPath('data.already_received', $retry === 1);
        }
        $this->assertDatabaseHas('reservations', ['id' => $secondId, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('point_transactions', ['event_key' => 'receipt:'.$secondId, 'amount' => -1]);
        $this->assertDatabaseCount('point_transactions', $count + 1);
    }

    public function test_booking_rejects_past_times_hub_hours_and_insufficient_balance(): void
    {
        $this->withToken($this->bearer($this->student));
        $book = $this->availableBook();
        $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(6, 0);
        $input = ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()];
        $this->postJson('/api/v1/books/'.$book->id.'/reservations', $input)->assertUnprocessable();
        $this->postJson('/api/v1/books/'.$book->id.'/reservations', ['starts_at' => now()->subDay()->toIso8601String(), 'ends_at' => now()->toIso8601String()])->assertUnprocessable();
        $this->withToken($this->bearer(User::factory()->create(['role' => 'student'])))->postJson('/api/v1/books/'.$book->id.'/reservations', $input)->assertUnprocessable();
    }

    public function test_preview_is_read_only_and_receipt_is_atomic_idempotent_and_role_checked(): void
    {
        $id = $this->reserve();
        $book = $this->availableBook();
        $count = DB::table('point_transactions')->count();
        $this->postJson('/api/v1/receipts/preview', ['code' => 'STC:'.$book->qr_token])->assertOk()->assertJsonPath('data.can_confirm', true);
        $this->assertDatabaseCount('point_transactions', $count);
        $this->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => 'wrong', 'confirmed' => true])->assertUnprocessable();
        $this->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => $book->code])->assertUnprocessable();
        $other = User::where('email', 'student6@st.ueh.edu.vn')->firstOrFail();
        $this->withToken($this->bearer($other))->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => $book->code, 'confirmed' => true])->assertNotFound();
        $this->withToken($this->bearer($this->student));
        for ($retry = 0; $retry < 2; $retry++) {
            $this->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => $book->code, 'confirmed' => true])->assertOk()->assertJsonPath('data.already_received', $retry === 1);
        }
        $this->assertDatabaseCount('point_transactions', $count + 1);
        $this->assertDatabaseHas('point_transactions', ['event_key' => 'receipt:'.$id, 'amount' => -1]);
        $this->assertDatabaseHas('books', ['id' => $book->id, 'holder_id' => $this->student->id, 'hub_id' => null, 'is_lendable' => false]);
        $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => 'COMPLETED']);
    }

    public function test_expired_receipt_or_lost_balance_keeps_book_and_ledger_unchanged(): void
    {
        $id = $this->reserve();
        $book = $this->availableBook();
        $count = DB::table('point_transactions')->count();
        DB::table('point_transactions')->where('user_id', $this->student->id)->update(['amount' => 0]);
        $this->getJson('/api/v1/profile')->assertOk()->assertJsonPath('data.balance', 0);
        $this->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => $book->code, 'confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('point_transactions', $count);
        $this->assertDatabaseHas('books', ['id' => $book->id, 'holder_id' => null]);
        DB::table('reservations')->where('id', $id)->update(['expires_at' => now()->subSecond()]);
        $this->postJson('/api/v1/receipts/'.$id.'/confirm', ['code' => $book->code, 'confirmed' => true])->assertUnprocessable();
    }

    public function test_reoffer_requires_holder_campus_contact_and_no_open_booking(): void
    {
        $book = DB::table('books')->where('holder_id', $this->student->id)->firstOrFail();
        $this->withToken($this->bearer($this->student));
        $this->postJson('/api/v1/books/'.$book->id.'/lending', ['available' => true])->assertUnprocessable();
        $lending = ['available' => true, 'campus' => 'Cơ sở N', 'contact' => 'Zalo 0900000000', 'handover_opens_at' => '09:00', 'handover_closes_at' => '11:00'];
        $this->postJson('/api/v1/books/'.$book->id.'/lending', array_diff_key($lending, ['handover_opens_at' => true]))->assertUnprocessable();
        $this->postJson('/api/v1/books/'.$book->id.'/lending', array_replace($lending, ['handover_closes_at' => '08:00']))->assertUnprocessable();
        $this->postJson('/api/v1/books/'.$book->id.'/lending', $lending)->assertOk();
        $this->getJson('/api/v1/books?location=student')->assertOk()->assertJsonPath('data.0.id', $book->id)->assertJsonPath('data.0.location.opens_at', '09:00')->assertJsonPath('data.0.location.closes_at', '11:00');
        $other = User::where('email', 'student6@st.ueh.edu.vn')->firstOrFail();
        $this->withToken($this->bearer($other))->postJson('/api/v1/books/'.$book->id.'/lending', ['available' => false])->assertNotFound();
        $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(9, 0)->toImmutable();
        $end = $start->addHours(2);
        $this->postJson('/api/v1/books/'.$book->id.'/reservations', ['starts_at' => $start->subSecond()->toIso8601String(), 'ends_at' => $end->toIso8601String()])->assertUnprocessable();
        $this->postJson('/api/v1/books/'.$book->id.'/reservations', ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->addSecond()->toIso8601String()])->assertUnprocessable();
        $reservationId = $this->postJson('/api/v1/books/'.$book->id.'/reservations', ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String()])->assertCreated()->json('data.id');
        $this->withToken($this->bearer($this->student))->postJson('/api/v1/books/'.$book->id.'/lending', ['available' => false])->assertUnprocessable();
        $this->postJson('/api/v1/books/'.$book->id.'/lending', array_replace($lending, ['handover_opens_at' => '10:00']))->assertUnprocessable();
        $this->withToken($this->bearer($other))->postJson('/api/v1/receipts/'.$reservationId.'/confirm', ['code' => $book->code, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('books', ['id' => $book->id, 'holder_id' => $other->id, 'handover_opens_at' => null, 'handover_closes_at' => null]);
        $this->postJson('/api/v1/books/'.$book->id.'/lending', $lending)->assertOk();
        $this->withToken($this->bearer($this->student))->postJson('/api/v1/books/'.$book->id.'/lending', $lending)->assertNotFound();
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->withToken($this->bearer($admin))->postJson('/api/v1/admin/books/'.$book->id.'/actions/receive', ['hub_id' => 1, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('books', ['id' => $book->id, 'holder_id' => null, 'hub_id' => 1, 'handover_opens_at' => null, 'handover_closes_at' => null]);
        $this->getJson('/api/v1/books/'.$book->id)->assertOk()->assertJsonPath('data.location.opens_at', '08:00');
    }

    public function test_admin_mobile_reuses_review_qr_hub_and_student_writes_as_json(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->withToken($this->bearer($admin));
        $id = DB::table('books')->where('status', 'PENDING')->value('id');
        $this->getJson('/api/v1/admin/books?status=PENDING')->assertOk()->assertJsonPath('data.0.status', 'PENDING');
        $this->postJson('/api/v1/admin/books/'.$id.'/actions/approve', ['confirmed' => true])->assertOk();
        $this->postJson('/api/v1/admin/books/'.$id.'/qr')->assertOk();
        $this->getJson('/api/v1/admin/books/'.$id.'/qr')->assertOk()->assertJsonStructure(['data' => ['code', 'image']]);
        $hub = DB::table('hubs')->where('is_active', true)->firstOrFail();
        $count = DB::table('point_transactions')->count();
        for ($retry = 0; $retry < 2; $retry++) {
            $this->postJson('/api/v1/admin/books/'.$id.'/actions/apply', ['confirmed' => true, 'hub_id' => $hub->id])->assertOk();
        }
        $this->assertDatabaseCount('point_transactions', $count + 1);
        $this->assertDatabaseHas('books', ['id' => $id, 'status' => 'ACTIVE', 'hub_id' => $hub->id]);
        $this->getJson('/api/v1/admin/lookup?code='.DB::table('books')->where('id', $id)->value('code'))->assertOk()->assertJsonPath('data.id', $id);
        $student = User::factory()->create(['role' => 'student', 'student_code' => '31239999999']);
        $student->createToken('mobile');
        $this->putJson('/api/v1/admin/students/'.$student->id, ['name' => 'Sinh viên cập nhật', 'email' => $student->email, 'student_code' => $student->student_code, 'is_active' => false, 'role' => 'admin'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $student->id, 'name' => 'Sinh viên cập nhật', 'role' => 'student', 'is_active' => false]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $student->id]);
        $this->getJson('/api/v1/admin/students/'.$student->id)->assertOk()->assertJsonMissingPath('data.user.password');
        $this->postJson('/api/v1/admin/hubs', ['name' => 'Hub kiểm thử', 'campus' => 'Cơ sở B', 'address' => '279 Nguyễn Tri Phương', 'location' => 'Quầy 1', 'opens_at' => '08:00', 'closes_at' => '17:00', 'contact' => '02800000000', 'is_active' => true])->assertOk();
        $this->assertDatabaseHas('hubs', ['name' => 'Hub kiểm thử', 'is_active' => true]);
    }
}
