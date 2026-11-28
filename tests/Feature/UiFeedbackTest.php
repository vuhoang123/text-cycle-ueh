<?php

namespace Tests\Feature;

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

class UiFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stc.demo_data' => true, 'stc.admin_password' => 'test-password']);
        Cache::flush();
        Mail::fake();
        Storage::fake('local');
        $this->seed();
    }

    private function token(string $email): void
    {
        Auth::forgetGuards();
        $this->withToken(User::where('email', $email)->firstOrFail()->createToken('test')->plainTextToken);
    }

    public function test_identify_returns_admin_password_step_without_token_or_otp(): void
    {
        $this->postJson('/api/v1/auth/identify', ['email' => 'ADMIN@MAIL.COM', 'role' => 'student'])->assertOk()->assertExactJson(['data' => ['role' => 'admin']]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('login_codes', 0);
        Mail::assertNothingSent();
    }

    public function test_identify_creates_local_student_challenge_without_authenticating(): void
    {
        $this->app->instance('env', 'local');
        $result = $this->postJson('/api/v1/auth/identify', ['email' => 'student3@st.ueh.edu.vn', 'role' => 'admin'])->assertOk()->assertJsonPath('data.role', 'student')->assertJsonMissingPath('data.token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $row = DB::table('login_codes')->first();
        $this->assertTrue(Hash::check('123456', $row->code_hash));
        $this->postJson('/api/v1/auth/verify', ['email' => 'student3@st.ueh.edu.vn', 'code' => '123456', 'challenge' => $result->json('challenge')])->assertOk()->assertJsonPath('data.user.role', 'student');
        Mail::assertNothingSent();
    }

    public function test_identify_rejects_unknown_inactive_and_invalid_email_before_credentials_step(): void
    {
        User::where('email', 'student2@st.ueh.edu.vn')->update(['is_active' => false]);
        foreach (['unknown@example.com', 'student2@st.ueh.edu.vn', 'not-an-email'] as $email) {
            $this->postJson('/api/v1/auth/identify', ['email' => $email])->assertUnprocessable()->assertJsonValidationErrors('email')->assertJsonMissingPath('data.role');
        }
        Mail::assertNothingSent();
    }

    public function test_production_demo_otp_requires_challenge_and_is_consumed_once_without_mail(): void
    {
        $this->app->instance('env', 'production');
        config(['stc.demo_otp' => true]);
        $result = $this->postJson('/api/v1/auth/identify', ['email' => 'student3@st.ueh.edu.vn'])->assertOk();
        $input = ['email' => 'student3@st.ueh.edu.vn', 'code' => '123456', 'challenge' => $result->json('challenge')];
        $this->assertTrue(Hash::check('123456', DB::table('login_codes')->value('code_hash')));
        $this->postJson('/api/v1/auth/verify', array_replace($input, ['challenge' => str_repeat('x', 48)]))->assertUnprocessable();
        $this->postJson('/api/v1/auth/verify', $input)->assertOk()->assertJsonPath('data.user.role', 'student');
        $this->postJson('/api/v1/auth/verify', $input)->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_student_can_add_keep_remove_multiple_condition_images_with_signed_urls(): void
    {
        $this->token('student3@st.ueh.edu.vn');
        $input = ['title' => 'Sách nhiều ảnh', 'condition' => 'Có hư hỏng', 'consent' => true];
        $count = DB::table('point_transactions')->count();
        $created = $this->postJson('/api/v1/contributions', $input + [
            'cover' => UploadedFile::fake()->image('cover.jpg'), 'copyright' => UploadedFile::fake()->image('copyright.png'),
            'condition_photos' => [UploadedFile::fake()->image('damage1.jpg'), UploadedFile::fake()->image('damage2.png')],
        ])->assertOk()->assertJsonCount(2, 'data.condition_photos');
        $bookId = $created->json('data.id');
        $photos = $created->json('data.condition_photos');
        $this->get($photos[0]['url'])->assertOk();
        $this->get('/api/v1/books/'.$bookId.'/images/condition?photo='.$photos[0]['id'])->assertForbidden();
        $edited = $this->postJson('/api/v1/contributions/'.$bookId, $input + [
            'remove_condition_photos' => [$photos[0]['id']], 'condition_photos' => [UploadedFile::fake()->image('damage3.jpg')],
        ])->assertOk()->assertJsonCount(2, 'data.condition_photos');
        $this->assertSame($photos[1]['id'], $edited->json('data.condition_photos.0.id'));
        $this->get($photos[0]['url'])->assertNotFound();
        $this->assertDatabaseCount('point_transactions', $count);
        $this->assertDatabaseHas('books', ['id' => $bookId, 'status' => 'PENDING']);
        $paths = json_decode(DB::table('books')->where('id', $bookId)->value('condition_paths'), true);
        $this->assertCount(2, $paths);
        Storage::disk('local')->assertExists($paths);
    }

    public function test_admin_web_can_upload_and_display_condition_photos(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin);
        $this->post(route('admin.books.store'), ['title' => 'Sách tại quầy', 'condition' => 'Có ghi chú', 'condition_photos' => [UploadedFile::fake()->image('note1.jpg'), UploadedFile::fake()->image('note2.png')]])->assertSessionHasNoErrors();
        $book = DB::table('books')->where('title', 'Sách tại quầy')->firstOrFail();
        $this->get(route('admin.book', $book->id))->assertOk()->assertSee('Ảnh tình trạng sách')->assertSee('action-confirm')->assertSee('remove_condition_photos[]', false);
        $this->get(route('admin.books.image', ['id' => $book->id, 'kind' => 'condition']))->assertOk();
        $this->getJson(route('admin.books.image', ['id' => $book->id, 'kind' => 'condition', 'photo' => ['invalid']]))->assertUnprocessable();
        $this->put(route('admin.books.update', $book->id), ['title' => 'Sách tại quầy', 'condition' => 'Có ghi chú', 'remove_condition_photos' => null])->assertSessionHasNoErrors();
        $this->assertCount(2, json_decode($book->condition_paths, true));
    }

    public function test_condition_image_limits_and_removal_ownership_prevent_changes(): void
    {
        $this->token('admin@mail.com');
        $count = DB::table('books')->count();
        $input = ['title' => 'Không hợp lệ', 'condition' => 'Tốt'];
        $this->postJson('/api/v1/admin/books', $input + ['condition_photos' => [UploadedFile::fake()->create('file.txt')]])->assertUnprocessable()->assertJsonValidationErrors('condition_photos.0');
        $this->postJson('/api/v1/admin/books', $input + ['condition_photos' => [UploadedFile::fake()->image('large.jpg')->size(5121)]])->assertUnprocessable()->assertJsonValidationErrors('condition_photos.0');
        $this->postJson('/api/v1/admin/books', $input + ['condition_photos' => array_map(fn ($i) => UploadedFile::fake()->image('photo'.$i.'.jpg'), range(1, 11))])->assertUnprocessable()->assertJsonValidationErrors('condition_photos');
        $this->postJson('/api/v1/admin/books', $input + ['remove_condition_photos' => [str_repeat('a', 64)]])->assertUnprocessable();
        $this->assertDatabaseCount('books', $count);
    }

    public function test_admin_student_drawer_hub_search_and_switch_keep_business_guards(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get(route('admin.students'))->assertOk()->assertSee('dialog drawer', false)->assertSee('Sách đã đóng góp')->assertSee('Sửa thông tin');
        $this->get(route('admin.hubs', ['q' => 'cƠ SỞ h']))->assertOk()->assertSee('Hub mẫu - Cơ sở H')->assertDontSee('Hub mẫu - Cơ sở N')->assertSee('role="switch"', false);
        $this->get(route('admin.hubs', ['q' => ['invalid']]))->assertSessionHasErrors('q');
        $hub = DB::table('hubs')->where('campus', 'Cơ sở H')->firstOrFail();
        $input = (array) $hub;
        $input['is_active'] = true;
        $this->put(route('admin.hubs.update', $hub->id), $input)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hubs', ['id' => $hub->id, 'is_active' => true]);
        $reservation = DB::table('reservations')->where('status', 'ACTIVE')->firstOrFail();
        $occupiedHub = DB::table('books')->where('id', $reservation->book_id)->value('hub_id');
        $input = (array) DB::table('hubs')->find($occupiedHub);
        $input['is_active'] = false;
        $this->put(route('admin.hubs.update', $occupiedHub), $input)->assertSessionHasErrors('action');
        $this->assertDatabaseHas('hubs', ['id' => $occupiedHub, 'is_active' => true]);
    }

    public function test_profile_book_dates_use_receipt_history_and_hide_it_from_other_students(): void
    {
        $this->token('student1@st.ueh.edu.vn');
        $profile = $this->getJson('/api/v1/profile')->assertOk();
        $book = $profile->json('data.holding.0');
        $this->assertNotEmpty($book['received_at']);
        $this->assertNotEmpty($book['created_at']);
        $this->assertNotEmpty($book['applied_at']);
        DB::table('books')->where('id', $book['id'])->update(['is_lendable' => true, 'handover_campus' => 'Cơ sở N']);
        $this->token('student2@st.ueh.edu.vn');
        $this->getJson('/api/v1/books/'.$book['id'])->assertOk()->assertJsonPath('data.received_at', null);
    }

    public function test_qr_preview_failure_codes_do_not_receive_books_or_change_points(): void
    {
        $this->token('student3@st.ueh.edu.vn');
        $user = User::where('email', 'student3@st.ueh.edu.vn')->firstOrFail();
        $count = DB::table('point_transactions')->count();
        $holders = DB::table('books')->orderBy('id')->pluck('holder_id', 'id')->all();
        $this->postJson('/api/v1/receipts/preview', ['code' => 'QR-UNKNOWN'])->assertNotFound()->assertJsonPath('error_code', 'unknown_code')->assertJsonStructure(['balance']);
        $unavailable = DB::table('books')->where('status', 'PENDING')->firstOrFail();
        $this->postJson('/api/v1/receipts/preview', ['code' => $unavailable->code])->assertUnprocessable()->assertJsonPath('error_code', 'unavailable');
        $other = DB::table('reservations')->where('status', 'ACTIVE')->where('user_id', '!=', $user->id)->firstOrFail();
        $otherCode = DB::table('books')->where('id', $other->book_id)->value('code');
        $this->postJson('/api/v1/receipts/preview', ['code' => $otherCode])->assertUnprocessable()->assertJsonPath('error_code', 'reserved_other')->assertJsonMissingPath('user_id')->assertJsonMissingPath('contact');
        $own = DB::table('reservations')->where('status', 'ACTIVE')->where('user_id', $user->id)->firstOrFail();
        DB::table('reservations')->where('id', $own->id)->update(['expires_at' => now()->subMinute()]);
        $ownCode = DB::table('books')->where('id', $own->book_id)->value('code');
        $this->postJson('/api/v1/receipts/preview', ['code' => $ownCode])->assertUnprocessable()->assertJsonPath('error_code', 'expired');
        $wrong = DB::table('books')->where('status', 'ACTIVE')->whereNull('holder_id')->whereNotIn('id', [$own->book_id, $other->book_id])->firstOrFail();
        $this->postJson('/api/v1/receipts/preview', ['code' => $wrong->code])->assertUnprocessable()->assertJsonPath('error_code', 'wrong_book');
        $this->assertDatabaseCount('point_transactions', $count);
        $this->assertSame($holders, DB::table('books')->orderBy('id')->pluck('holder_id', 'id')->all());
    }

    public function test_student_names_use_vietnamese_given_name_order_before_pagination(): void
    {
        User::where('role', 'student')->update(['name' => 'Nguyễn Z']);
        $names = ['An', 'Anh', 'Ánh', 'Bảo', 'Bình', 'Châu', 'Dũng', 'Đức', 'Giang', 'Hà', 'Hằng', 'Huy', 'Khánh', 'Lan'];
        foreach (array_reverse($names) as $name) {
            User::factory()->create(['name' => 'Võ '.$name, 'role' => 'student']);
        }
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get(route('admin.students'))->assertOk()->assertViewHas('students', fn ($students) => $students->pluck('name')->all() === array_map(fn ($name) => 'Võ '.$name, array_slice($names, 0, 12)));
        $this->get(route('admin.students', ['page' => 2]))->assertOk()->assertViewHas('students', fn ($students) => $students->getCollection()->take(2)->pluck('name')->all() === ['Võ Khánh', 'Võ Lan']);
    }

    public function test_archive_saves_long_reason_without_bypassing_circulation_guards(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $book = DB::table('books')->where('status', 'ACTIVE')->whereNull('holder_id')->whereNotIn('id', DB::table('reservations')->where('status', 'ACTIVE')->select('book_id'))->firstOrFail();
        $this->post(route('admin.books.action', [$book->id, 'archive']))->assertSessionHasErrors('reason');
        $reason = str_repeat('Sách hỏng.', 50);
        $this->post(route('admin.books.action', [$book->id, 'archive']), ['reason' => $reason])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('books', ['id' => $book->id, 'status' => 'ARCHIVED', 'is_lendable' => false]);
        $this->assertDatabaseHas('book_events', ['book_id' => $book->id, 'description' => 'Ngừng lưu thông: '.$reason]);
        $held = DB::table('books')->whereNotNull('holder_id')->firstOrFail();
        $this->post(route('admin.books.action', [$held->id, 'archive']), ['reason' => $reason])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('books', ['id' => $held->id, 'status' => $held->status]);
    }

    public function test_contributor_search_keeps_student_validation_and_applied_book_lock(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.books'))->assertOk()->assertSee('data-searchable-select', false);
        $input = ['title' => 'Sách tại quầy', 'condition' => 'Tốt'];
        $this->post(route('admin.books.store'), $input + ['contributor_id' => $admin->id])->assertSessionHasErrors('contributor_id');
        $book = DB::table('books')->whereNotNull('applied_at')->whereNotNull('contributor_id')->firstOrFail();
        $this->get(route('admin.book', $book->id))->assertOk()->assertSee('data-searchable-select disabled', false);
        $this->put(route('admin.books.update', $book->id), $input + ['contributor_id' => null])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('books', ['id' => $book->id, 'contributor_id' => $book->contributor_id]);
    }
}
