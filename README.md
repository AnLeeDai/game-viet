# Game Việt

## Chạy local với MiniServer

1. Bật PostgreSQL trên MiniServer và tạo hai database `gameviet_schema` và `gameviet_test`.
2. Khi thiết lập lần đầu, sao chép `.env.example` thành `.env` và điền `DB_PASSWORD` của MiniServer. Cấu hình mẫu dùng `pgsql`, máy chủ `127.0.0.1`, cổng `5433` và tài khoản `miniserver`.
3. Chạy `composer setup` khi cài mới, sau đó chạy `composer dev`. Khi cập nhật dự án đã có dữ liệu, giữ nguyên `APP_KEY` và chạy `php artisan migrate`.

Ứng dụng lưu dữ liệu trong `gameviet_schema`. Lệnh `php artisan test` dùng riêng `gameviet_test` và có thể xóa các bảng trong database kiểm thử này.

## Triển khai từ GitHub lên Render Free

1. Vào [Render Dashboard](https://dashboard.render.com/) và chọn **New → Blueprint**.
2. Kết nối repo `AnLeeDai/game-viet`, chọn nhánh `master` và giữ đường dẫn `render.yaml` ở thư mục gốc.
3. Kiểm tra web `game-viet` và PostgreSQL `game-viet-db` đều dùng gói **Free** tại Singapore rồi chọn **Deploy Blueprint**.
4. Khi web chuyển sang **Live**, mở địa chỉ Render cấp. Kiểm tra `/up` và thử đăng ký, đăng nhập, tạo phòng.

[Blueprint](https://render.com/docs/infrastructure-as-code) tự sinh `APP_KEY` và cấp `DB_URL` qua mạng nội bộ. Container lấy địa chỉ HTTPS từ `RENDER_EXTERNAL_URL`, chạy migration khi khởi động và chạy lịch Laravel cùng web. Khi dùng tên miền riêng, đặt `APP_URL` thành URL HTTPS của tên miền đó.

PostgreSQL trên Render và MiniServer đều dùng tên `gameviet_schema` và lưu dữ liệu độc lập. Giữ nguyên `APP_KEY` khi triển khai lại và không đưa tệp `.env` lên GitHub.

## Giới hạn cần lưu ý

- [Render Free](https://render.com/docs/free) cho phép một PostgreSQL Free hoạt động trong mỗi workspace. **Database hết hạn sau 30 ngày**. Hãy sao lưu và chuyển dữ liệu trước hạn nếu cần giữ tài khoản và số dư Vietcoin.
- Sau 15 phút không có truy cập, web ngủ. Lịch dọn phòng, đối soát và thu nợ tạm dừng đến khi web chạy lại.
- Mặc định `MAIL_MAILER=array` nên hệ thống chưa gửi email xác minh hay đặt lại mật khẩu. Cần cấu hình dịch vụ gửi mail qua API để dùng các chức năng này.
