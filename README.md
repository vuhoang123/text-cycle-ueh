# Smart Text-Cycle Admin

Laravel 13 + Blade. Giao diện tiếng Việt, đăng nhập Admin bằng email/mật khẩu, dữ liệu lưu DB. Không cần Node hoặc build frontend.

## Chạy trên máy hiện tại

```powershell
cd F:\smart-text-cycle-admin
.\start.ps1
```

Mở <http://127.0.0.1:8765>. Admin đầu tiên: `admin@mail.com`.

Máy hiện tại có PHP portable tại `.tools/php/` (không đưa vào Git). Script cũng dùng được PHP trong PATH nếu không có thư mục này. SQLite local đã migrate và seed dữ liệu mẫu; các ảnh demo được ghi rõ là ảnh minh họa.

## Đăng nhập Admin

- Admin đăng nhập bằng email và mật khẩu; không gửi OTP. API mobile cấp OTP `123456` khi `APP_ENV=local` hoặc `DEMO_OTP=true`, không gửi email. Vẫn phải yêu cầu mã trước, dùng challenge còn hạn và tài khoản sinh viên đang hoạt động. Tắt `DEMO_OTP` và cấu hình mail trước khi dùng dữ liệu thật.
- Đặt `ADMIN_EMAIL` và `ADMIN_PASSWORD` trong `.env` trước khi chạy `php artisan db:seed`. Mật khẩu khởi tạo phải dài 12–72 byte, được hash khi lưu DB; không có mật khẩu mặc định trong source.
- Seeder chỉ khởi tạo mật khẩu khi Admin chưa có mật khẩu, không đổi mật khẩu hiện có khi seed lại. Không commit `.env`.
- Máy local hiện đã có tài khoản `admin@mail.com`; mật khẩu khởi tạo nằm ở `ADMIN_PASSWORD` trong `.env`.
- Giới hạn 5 lần đăng nhập sai theo email/IP trong 60 giây. Chỉ Admin đang hoạt động được đăng nhập; sinh viên không vào được khu vực quản trị.
- `ADMIN_EMAIL` dùng để tạo/cấp quyền Admin khi seed trên máy chủ; không có đăng ký Admin công khai. Đổi email này không tự thu hồi Admin cũ.

## Phạm vi đã dựng

- Sách: tìm/lọc, thêm/sửa, ảnh bìa và bản quyền riêng tư, tối đa 10 ảnh tình trạng (5 MB/ảnh); duyệt/từ chối; QR thật có bản in; Applied thưởng +10 đúng một lần; nhập kho không thưởng; ngừng lưu thông có kiểm tra lịch/người giữ; lịch sử thao tác. Các thao tác ghi dữ liệu có modal xác nhận; ngày/giờ có picker.
- Sinh viên: thêm/sửa/xem point, sách đang giữ và giao dịch gần nhất; ngừng tài khoản bị chặn khi còn sách/lịch hiệu lực.
- Hub: thêm/sửa/bật/tắt, giờ nhận; chặn thay đổi nơi/giờ nhận khi còn lịch.
- Lịch nhận: xem/lọc, tự đánh dấu hết hạn, hủy có lý do; hub đóng/sách hỏng sẽ khóa cuốn khỏi nhận đặt mới.
- Point cuối kỳ: số dư từ ledger, xác nhận tỷ lệ R trước khi xuất, xuất `.xlsx` có snapshot và chống công thức từ chuỗi người dùng; chốt chỉ khi đủ điều kiện. Kỳ mới số dư 0, giữ lịch sử và người giữ.

Một backend, Query Builder và một lớp nghiệp vụ dùng chung; chưa thêm repository/interface hoặc frontend framework cho Admin web. Native CSS và `dialog` để giảm bước build. Thư viện thêm phục vụ QR (`endroid/qr-code`), `.xlsx` (`phpoffice/phpspreadsheet`) và token mobile (`laravel/sanctum`). Laravel Boost là dev dependency theo hướng dẫn bootstrap của Laravel skeleton.

## Ứng dụng mobile

Project Expo + TypeScript nằm tại `F:\smart-text-cycle-mobile`; sinh viên/admin dùng chung source và phân giao diện theo role từ API. Xem [README mobile](../smart-text-cycle-mobile/README.md) để chạy trên điện thoại thật: cùng Wi-Fi, Laravel lắng nghe IP LAN, Expo chạy `-Lan` và API URL dùng IP máy tính.

`start.ps1` mặc định lắng nghe `127.0.0.1`; chạy `.\start.ps1 -ListenAddress '192.168.1.137'` để phục vụ điện thoại qua Wi-Fi hiện tại. Hướng dẫn mobile có cấu hình API LAN, OTP local và các bước kiểm tra camera/QR/point.

## Cài trên máy khác

PHP 8.4+ với curl, fileinfo, mbstring, openssl, pdo_sqlite hoặc pdo_pgsql, zip, gd, intl; Composer 2.

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve --host=127.0.0.1 --port=8765
```

Trên PowerShell, dùng `Copy-Item .env.example .env` thay `cp` nếu cần. `.env.example` mặc định `DEMO_DATA=false`; chỉ bật khi muốn dữ liệu mẫu. Seeder không tạo lại dữ liệu mẫu nếu bảng sách đã có dữ liệu. Không chạy `migrate:fresh` trên DB cần giữ.

PostgreSQL: đổi `DB_CONNECTION=pgsql` và các `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` trước khi migrate. Không đổi kết nối để trông chờ tự chuyển dữ liệu SQLite; cần quy trình di chuyển riêng.

## Kiểm tra

```powershell
.\.tools\php\php.exe artisan test
.\.tools\php\php.exe vendor\bin\pint --dirty
```

## Giới hạn hiện tại

- API mobile đã hỗ trợ OTP sinh viên, đăng nhập Admin, đóng góp ảnh, đặt/hủy lịch, xem trước và xác nhận nhận sách, cho mượn tiếp, hồ sơ và thao tác quản trị. Kiểm tra camera/chọn ảnh/SecureStore trên thiết bị thật theo README mobile.
- Màn point yêu cầu xác nhận lại R cho mỗi kỳ; hỗ trợ bản xuất rỗng để đối chiếu và giữ kỳ mở khi tạo file lỗi.
- Local dùng SQLite; transaction và unique index bảo vệ các thao tác hiện có. Cần kiểm tra đồng thời với PostgreSQL trước vận hành thật.
- Demo dùng giờ hub hằng ngày, point +10 và R = 0,1; làm tròn ĐRL 2 chữ số. Quy tắc theo ngày trong tuần, hạn mượn/mất sách và chính sách ĐRL cần được chốt.
- Khóa dòng kỳ giúp giữ Applied/chốt nhất quán với tải demo. Chỉ tối ưu khi đo có nghẽn. QR tĩnh định danh sách, không chứng minh việc bàn giao thực tế.
- Chưa có email/SMS/push báo hủy lịch, SSO, job nền hay phân quyền nhiều cấp. Thêm khi có yêu cầu; trạng thái hủy được lưu trong ứng dụng.
- Cấu hình deploy nằm ở `Dockerfile`, `docker-entrypoint.sh`, `render.yaml` và `.env.production.example`. Secret thật không được đưa vào Git hoặc Docker image.

## Deploy demo: admin + API + DB

Admin web và API `/api/v1` chạy chung một Docker service trên Render Free; PostgreSQL dùng Neon Free, ảnh và Excel dùng bucket AWS S3 riêng tư. Chọn Singapore cho cả ba. Không dùng SQLite hoặc lưu ảnh trên filesystem của Render: file ở đó mất khi service restart/spin down. Session, cache và token lưu trong PostgreSQL; ảnh và bản Excel dùng S3 qua `FILESYSTEM_DISK=s3`. AWS S3 tính phí theo sử dụng ngoài hạn mức miễn phí của tài khoản.

1. Chạy `composer install` nếu dựng lại source; adapter S3 đã có trong `composer.json` / `composer.lock`. Push source lên Git repository để Render lấy code; không commit secret.
2. Tạo Neon project Free ở AWS Singapore. Trong Connect, tắt Connection pooling rồi lấy PostgreSQL connection string, đặt vào `DB_URL` kèm `sslmode=require`. Demo chạy migrate lúc khởi động và dùng kết nối trực tiếp với tối đa 4 Apache workers. Tạo bucket AWS S3 riêng tư, bật Block all public access, dùng SSE-S3. Cấp IAM user riêng quyền đọc/ghi/xóa object và liệt kê chỉ bucket đó; đặt key vào Render. Giữ `AWS_DEFAULT_REGION=ap-southeast-1`, `AWS_USE_PATH_STYLE_ENDPOINT=false`, để trống `AWS_ENDPOINT`. Nếu dùng Neon Object Storage thay thế, điền endpoint và bật path style theo [hướng dẫn Neon](https://neon.com/docs/storage/get-started).
3. Trong Render, tạo Blueprint từ repository và `render.yaml`. Giữ plan **Free**, điền các ô secret theo `.env.production.example`. `APP_KEY` lấy từ `php artisan key:generate --show --no-interaction`; tạo một lần và giữ nguyên qua các lần deploy. Đặt mật khẩu Admin mới dài 12–72 byte. `APP_URL` tự lấy từ `RENDER_EXTERNAL_URL`; nếu dùng domain riêng thì đặt URL HTTPS đó vào `APP_URL`.
4. Demo giữ `DEMO_OTP=true`, `MAIL_MAILER=array`: sinh viên dùng mã `123456`, không cần SMTP. Bất kỳ ai biết email sinh viên đang hoạt động đều có thể đăng nhập bằng mã này, vì vậy chỉ dùng dữ liệu mẫu. Challenge, hạn 5 phút, giới hạn số lần thử và dùng mã một lần vẫn được áp dụng. Admin vẫn dùng mật khẩu.
5. Deploy. Container tự migrate, seed idempotent và cache cấu hình/route/view trước khi mở Apache. Không chạy `migrate:fresh` hoặc tự đổi `APP_KEY`. Sau lần đầu có thể đổi `SEED_DATABASE=false`; `DEMO_DATA=true` chỉ tạo dữ liệu mẫu khi bảng sách còn trống. Chưa tự chuyển dữ liệu SQLite local lên Neon.

Địa chỉ sau deploy:

- Admin: [smart-text-cycle.onrender.com/login](https://smart-text-cycle.onrender.com/login)
- API: `https://smart-text-cycle.onrender.com/api/v1`
- Health check: [smart-text-cycle.onrender.com/up](https://smart-text-cycle.onrender.com/up)

Admin demo dùng `admin@mail.com`; mật khẩu được tạo riêng khi deploy, lưu trong Render → Environment → `ADMIN_PASSWORD`. Bản cấu hình riêng trên máy ở `.env.production`, được Git và Docker bỏ qua. Sinh viên mẫu: `student1@st.ueh.edu.vn` đến `student6@st.ueh.edu.vn`, OTP `123456`. DB cloud là dữ liệu mẫu riêng, không phải bản sao SQLite local.

Mobile: đặt `EXPO_PUBLIC_API_URL=https://<service>.onrender.com/api/v1` trong `.env.local` của project mobile rồi khởi động lại Expo. Native app không cần thêm CORS; nếu có Expo web đã publish, thêm đúng origin HTTPS vào `MOBILE_WEB_ORIGINS`, phân cách bằng dấu phẩy. Không dùng `*` và không đưa DB/bucket/SMTP key vào app.

Render Free ngủ sau thời gian không có request; lần gọi API đầu có thể mất khoảng một phút. Giới hạn tham khảo: [Render Free](https://render.com/docs/free), [Neon Free](https://neon.com/docs/introduction/plans). Backup PostgreSQL và bucket trước khi nâng cấp hoặc thay đổi schema/storage.
