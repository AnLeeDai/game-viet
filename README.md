# Game Việt

## Triển khai từ GitHub lên Render Free

1. Vào [Render Dashboard](https://dashboard.render.com/) và chọn **New → Blueprint**.
2. Kết nối repo `AnLeeDai/game-viet`, chọn nhánh `master` và giữ đường dẫn `render.yaml` ở thư mục gốc.
3. Kiểm tra web `game-viet` và PostgreSQL `game-viet-db` đều dùng gói **Free** tại Singapore rồi chọn **Deploy Blueprint**.
4. Khi web chuyển sang **Live**, mở địa chỉ Render cấp. Kiểm tra `/up` và thử đăng ký, đăng nhập, tạo phòng.

[Blueprint](https://render.com/docs/infrastructure-as-code) tự sinh `APP_KEY` và cấp `DB_URL` qua mạng nội bộ. Container lấy địa chỉ HTTPS từ `RENDER_EXTERNAL_URL`, chạy migration khi khởi động và chạy lịch Laravel cùng web. Khi dùng tên miền riêng, đặt `APP_URL` thành URL HTTPS của tên miền đó.

PostgreSQL mới có tên `gameviet_schema`. Dữ liệu MySQL trên MiniServer vẫn nằm ở máy local. Giữ nguyên `APP_KEY` khi triển khai lại và không đưa tệp `.env` lên GitHub.

## Giới hạn cần lưu ý

- [Render Free](https://render.com/docs/free) cho phép một PostgreSQL Free hoạt động trong mỗi workspace. **Database hết hạn sau 30 ngày**. Hãy sao lưu và chuyển dữ liệu trước hạn nếu cần giữ tài khoản và số dư Vietcoin.
- Sau 15 phút không có truy cập, web ngủ. Lịch dọn phòng, đối soát và thu nợ tạm dừng đến khi web chạy lại.
- Mặc định `MAIL_MAILER=array` nên hệ thống chưa gửi email xác minh hay đặt lại mật khẩu. Cần cấu hình dịch vụ gửi mail qua API để dùng các chức năng này.
