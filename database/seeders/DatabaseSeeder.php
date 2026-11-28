<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $email = mb_strtolower(trim(config('stc.admin_email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $admin = User::firstOrNew(['email' => $email]);
            if (! $admin->password) {
                $password = config('stc.admin_password');
                if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
                    throw new RuntimeException('Đặt ADMIN_PASSWORD dài 12–72 byte trong .env trước khi tạo mật khẩu Admin.');
                }
                $admin->password = $password;
            }
            $admin->forceFill(['name' => $admin->exists ? $admin->name : 'STC Admin', 'role' => 'admin', 'is_active' => true])->save();
        }
        if (! DB::table('semesters')->exists()) {
            DB::table('semesters')->insert(['code' => 'HK1-2026-2027', 'ratio' => '0.1', 'is_active' => true, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (! config('stc.demo_data') || DB::table('books')->exists()) {
            return;
        }
        foreach (['cover' => 'SAMPLE BOOK COVER', 'copyright' => 'SAMPLE PUBLICATION PAGE'] as $kind => $caption) {
            $image = imagecreatetruecolor(420, 560);
            $background = imagecolorallocate($image, $kind === 'cover' ? 26 : 239, $kind === 'cover' ? 100 : 240, $kind === 'cover' ? 83 : 232);
            $text = imagecolorallocate($image, $kind === 'cover' ? 224 : 69, $kind === 'cover' ? 237 : 89, $kind === 'cover' ? 218 : 69);
            imagefill($image, 0, 0, $background);
            imagestring($image, 5, 35, 80, 'SMART TEXT-CYCLE', $text);
            imagestring($image, 4, 35, 230, $caption, $text);
            imagestring($image, 3, 35, 480, 'DEMO DATA - NOT A REAL DOCUMENT', $text);
            ob_start();
            imagepng($image);
            Storage::disk()->put('demo/'.$kind.'.png', ob_get_clean());
            imagedestroy($image);
        }
        DB::transaction(function () {
            $semester = DB::table('semesters')->where('is_active', true)->first();
            $students = [];
            foreach (['Nguyễn Kim Anh', 'Trần Bảo Châu', 'Lê Minh Đức', 'Phạm Thu Hà', 'Võ Quốc Bảo', 'Nguyễn Hoàng An'] as $index => $name) {
                $students[] = DB::table('users')->insertGetId(['name' => $name, 'email' => 'student'.($index + 1).'@st.ueh.edu.vn', 'student_code' => '3123102000'.($index + 1), 'contact' => 'Zalo 0900 000 00'.($index + 1), 'role' => 'student', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $hubs = [];
            foreach ([['B', '279 Nguyễn Tri Phương', 'Quầy 2, Tầng 1', true], ['N', 'Đường Nguyễn Văn Linh', 'Phòng A.102', true], ['H', '1A Hoàng Diệu', 'Quầy thư viện', false]] as [$campus, $address, $location, $active]) {
                $hubs[] = DB::table('hubs')->insertGetId(['name' => 'Hub mẫu - Cơ sở '.$campus, 'campus' => 'Cơ sở '.$campus, 'address' => $address, 'location' => $location, 'opens_at' => '08:00', 'closes_at' => '17:00', 'contact' => '028 0000 0001', 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
            }
            $definitions = [
                ['Tư duy thiết kế cho người mới bắt đầu', 'Nguyễn Văn An', 'ACTIVE', 0],
                ['Kinh tế vi mô', 'Gregory Mankiw', 'ACTIVE', 1],
                ['Thống kê ứng dụng', 'Phạm Minh Châu', 'ACTIVE', 2],
                ['Nguyên lý kế toán', 'Trần Thị Bình', 'APPROVED_AWAITING_QR', 3],
                ['Marketing căn bản', 'Philip Kotler', 'PENDING', 4],
                ['Giáo trình Luật kinh doanh', 'Nguyễn Thị Hồng', 'PENDING', 1],
                ['Quản trị học', 'Stephen Robbins', 'REJECTED', 5],
                ['Tài chính doanh nghiệp', 'Trần Ngọc Thơ', 'ACTIVE', 3],
                ['Nhập môn lập trình', 'Nguyễn Văn Bình', 'ACTIVE', 4],
                ['Toán cao cấp 1', 'Nguyễn Đình Trí', 'ACTIVE', 5],
                ['Kỹ năng giao tiếp', 'Lê Hoàng Anh', 'ARCHIVED', 1],
                ['Kinh tế quốc tế', 'Paul Krugman', 'APPROVED_AWAITING_QR', null],
            ];
            $books = [];
            foreach ($definitions as $index => [$title, $author, $status, $contributor]) {
                $applied = in_array($status, ['ACTIVE', 'ARCHIVED']);
                $holder = $index === 1 ? $students[0] : ($index === 8 ? $students[5] : null);
                $books[] = $id = DB::table('books')->insertGetId([
                    'code' => 'BK-'.str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT), 'title' => $title, 'author' => $author,
                    'publisher' => 'Nhà xuất bản mẫu', 'year' => 2022, 'condition' => 'Tốt', 'description' => 'Dữ liệu minh họa cho bản demo. Ảnh mẫu không phải ảnh sách thực tế.',
                    'cover_path' => 'demo/cover.png', 'copyright_path' => 'demo/copyright.png',
                    'contributor_id' => $contributor !== null ? $students[$contributor] : null,
                    'status' => $status, 'holder_id' => $holder, 'hub_id' => $applied && ! $holder ? $hubs[$index % 2] : null,
                    'qr_token' => $applied || $index === 3 ? Str::uuid()->toString() : null,
                    'applied_at' => $applied ? now()->subDays(7) : null, 'is_lendable' => $status === 'ACTIVE' && ! $holder,
                    'rejection_reason' => $status === 'REJECTED' ? 'Ảnh trang xuất bản bị mờ, cần chụp lại.' : null,
                    'created_at' => now()->subDays(10)->addHours($index), 'updated_at' => now()->subHours($index),
                ]);
                DB::table('book_events')->insert(['book_id' => $id, 'actor_id' => null, 'description' => 'Tạo dữ liệu minh họa: '.$status, 'created_at' => now()->subDays(7)]);
                if ($applied && $contributor !== null) {
                    DB::table('point_transactions')->insert(['user_id' => $students[$contributor], 'semester_id' => $semester->id, 'book_id' => $id, 'event_key' => 'contribution:'.$id, 'amount' => 10, 'description' => 'Đóng góp được tiếp nhận', 'created_at' => now()->subDays(7)]);
                }
            }
            foreach ([[1, 0], [8, 5]] as [$bookIndex, $userIndex]) {
                $reservation = DB::table('reservations')->insertGetId(['book_id' => $books[$bookIndex], 'user_id' => $students[$userIndex], 'semester_id' => $semester->id, 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(2), 'expires_at' => now()->subDays(3)->addHours(2)->addMinutes(30), 'cost' => 1, 'pickup_location' => 'Hub mẫu - Cơ sở B', 'status' => 'COMPLETED', 'created_at' => now()->subDays(4), 'updated_at' => now()->subDays(3)]);
                DB::table('point_transactions')->insert(['user_id' => $students[$userIndex], 'semester_id' => $semester->id, 'book_id' => $books[$bookIndex], 'event_key' => 'receipt:'.$reservation, 'amount' => -1, 'description' => 'Mượn sách thành công', 'created_at' => now()->subDays(3)]);
            }
            $start = now('Asia/Ho_Chi_Minh')->addDay()->setTime(14, 0)->utc();
            foreach ([[0, 2], [2, 3]] as [$bookIndex, $userIndex]) {
                DB::table('reservations')->insert(['book_id' => $books[$bookIndex], 'user_id' => $students[$userIndex], 'semester_id' => $semester->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHours(3), 'expires_at' => $start->copy()->addHours(3)->addMinutes(30), 'cost' => 1, 'pickup_location' => 'Hub mẫu - Cơ sở B', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }
}
