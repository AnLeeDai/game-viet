# Game Việt

## Chạy local với MiniServer

1. Bật PostgreSQL trên MiniServer và tạo hai database `gameviet_schema` và `gameviet_test`.
2. Khi thiết lập lần đầu, sao chép `.env.example` thành `.env` và điền `DB_PASSWORD` của MiniServer. Cấu hình mẫu dùng `pgsql`, máy chủ `127.0.0.1`, cổng `5433` và tài khoản `miniserver`.
3. Chạy `composer setup` khi cài mới, sau đó chạy `composer dev`. Khi cập nhật dự án đã có dữ liệu, giữ nguyên `APP_KEY` và chạy `php artisan migrate`.

Ứng dụng lưu dữ liệu trong `gameviet_schema`. Lệnh `php artisan test` dùng riêng `gameviet_test` và có thể xóa các bảng trong database kiểm thử này.

## Xác thực email

Mặc định `EMAIL_VERIFICATION_REQUIRED=false`. Tài khoản mới và tài khoản chưa xác thực có thể đăng nhập và chơi ngay. Hệ thống giữ nguyên trạng thái xác thực của từng email. Để yêu cầu xác thực trở lại, cấu hình gửi thư, đặt `EMAIL_VERIFICATION_REQUIRED=true` và triển khai lại. Ở local, chạy `php artisan optimize:clear` nếu đang dùng cache cấu hình hoặc route.

Mật khẩu khi đăng ký, đổi hoặc đặt lại cần ít nhất 6 ký tự. Tài khoản cũ vẫn đăng nhập bằng mật khẩu hiện tại.

## Quà khởi nghiệp và đối soát

Đăng ký mới nhận 10.000.000 Vietcoin một lần từ hệ thống. Quà và tài khoản được ghi trong cùng một giao dịch. Mỗi IP được tạo tối đa 5 tài khoản trong 10 phút.

Bot kế toán chạy mỗi 5 phút qua Laravel Scheduler. Trong `/admin`, chọn **Đối soát ngay** để kiểm tra số dư, chuỗi bút toán, hai bên chuyển khoản và tiền giữ, trả của các ván. Lệnh chuyển tiền sẽ dừng nếu số dư một trong hai ví khác bút toán mới nhất. Khi từ 3 tài khoản mới cùng gửi tiền cho một ví trong vòng một giờ sau khi đăng ký, bot cảnh báo trong 24 giờ để quản trị viên kiểm tra. Bot không tự khóa ví hoặc sửa lịch sử.

## Khởi tạo quản trị viên

Điền `ADMIN_USERNAME`, `ADMIN_EMAIL` và `ADMIN_PASSWORD` trong `.env` local hoặc Environment của web service trên Render. Tên đăng nhập gồm 3–64 ký tự chữ Latin, số, dấu chấm, gạch ngang hoặc gạch dưới. Mật khẩu cần ít nhất 6 ký tự. Giữ kín các giá trị thật và không đặt tiền tố `VITE_`.

Khi cài local, chạy `php artisan db:seed --class=AdminSeeder` sau migration. Trên Render, ứng dụng tự chạy lệnh này mỗi lần khởi động. Seed chỉ tạo một quản trị viên và cấp 10.000.000.000 Vietcoin đúng một lần. Khi nâng cấp, migration bổ sung phần còn thiếu để ví quản trị hiện có đạt 10 tỷ và ghi khoản cấp vào sao kê. Ví đã vượt mức này giữ nguyên số dư. Nếu email đã thuộc người chơi khác, seed dừng để tránh cấp nhầm quyền. Sau khi tạo thành công, quản trị viên có thể đổi mật khẩu trong phần Bảo mật. Các lần deploy sau giữ nguyên mật khẩu và số dư hiện tại.

Đăng nhập bằng email hoặc tên quản trị và vào `/admin` để tra cứu, khóa, mở khóa hoặc chuyển Vietcoin cho người chơi. Quỹ máy dùng chung ví này. Cờ vua, cờ tướng và bi-a giữ một phần cược bằng mức người chơi đặt. Mỗi máy Liêng giữ tối đa ba lần mức cọc trước khi chia bài và hoàn phần chưa dùng sau ván. Người chơi có thể chơi thử khi quỹ máy chưa được thiết lập.

Trong `/admin`, chọn **Xem 17 máy** để xem khoản giữ của từng máy theo game. Tên và mã máy do máy chủ quản lý trong `app/Arcade/GameBots.php`. Mã máy dùng để đối chiếu ván đấu và sao kê. Tất cả giao dịch dùng tài khoản Vietcoin của quản trị viên.

## Bàn Liêng

Bàn mới mặc định bật **Cân bằng**. Mỗi ghế được góp tối đa 3 lần cọc trong cả ván, kể cả phần cọc ban đầu. Người chơi có thể tắt tùy chọn khi tạo bàn. Khi đó, người thật chơi theo số dư khả dụng và máy vẫn có trần 3 lần cọc. Bàn đang chơi giữ cấu hình cũ.

## Bàn Phỏm

Mở `/game-online/phom` để đấu với 3 máy hoặc vào `/game-online/phom/phong` để lập bàn từ 2 đến 4 ghế. Bàn online yêu cầu đăng nhập. Mỗi người đánh 4 lượt, không tái. Máy chủ kiểm tra từng lá ăn thuộc một phỏm riêng, tự hạ và gửi bài ở lượt cuối. Khi bằng điểm, người hạ trước xếp trên. Người chơi có 25 giây cho mỗi thao tác online và 90 giây để kết nối lại.

Mỗi ghế giữ trước 15 cọc, kể cả máy. Với 3 máy, ví quản trị cần đủ 45 cọc. Cuối ván, hệ thống hoàn phần dư và ghi có riêng theo từng người trả. Bàn cọc 0 chỉ tính điểm.

- Hạng 2, 3, 4 trả người thắng lần lượt 1, 2, 3 cọc. Móm hoặc bỏ ván trả 4 cọc thay tiền hạng.
- Khi ù, mỗi đối thủ trả 5 cọc thay các mức trên. Người bị ăn lá thứ tư trả thêm 1 cọc cho người ăn.
- Nếu người ù đã ăn chốt hoặc ăn 3 lá của cùng một người, người cho ăn đền thay cả bàn, tối đa 15 cọc, đã gồm khoản chốt của họ.

Phỏm dùng chung hạ tầng phòng, vay và quyết toán với Liêng. Cột `game` phân biệt dữ liệu trong `lieng_rooms` và `lieng_wagers`. Không cần biến môi trường mới. Bộ kiểm thử riêng nằm ở `tests/Feature/PhomTest.php`.

## Vietcoin và phong độ máy

Ví và trang quản trị cộng tiền vào, tiền ra từ toàn bộ sao kê, bao gồm tiền giữ và hoàn cược. Các khoản cấp, giữ, quyết toán, vay, trả và chuyển tiền đi qua `VietcoinAccountant`. PostgreSQL đối chiếu số dư và các bút toán trước khi chốt giao dịch.

Trong mục **Xem 17 máy**, thành tích chỉ tính trên ván có cược đã quyết toán. Máy cờ và bi-a dùng kết quả thắng, hòa, thua. Máy Liêng và Phỏm tính theo lãi hoặc lỗ của từng ghế kể từ khi bật thống kê. Sau 10 ván, hệ thống xếp loại dựa trên thành tích so với mức kỳ vọng theo số ghế. Đây là chỉ số nội bộ. Khi phong độ giảm, máy cờ ưu tiên tìm sâu một phương án, máy bi-a tăng trọng số phòng thủ và máy Liêng giảm tần suất tố thử. Máy Phỏm tăng trọng số rủi ro khi chọn lá đánh, dựa trên bài của mình và những lá công khai. Máy chỉ nhận hệ số điều chỉnh của chính mình.

## Triển khai từ GitHub lên Render Free

1. Vào [Render Dashboard](https://dashboard.render.com/) và chọn **New → Blueprint**.
2. Kết nối repo `AnLeeDai/game-viet`, chọn nhánh `master` và giữ đường dẫn `render.yaml` ở thư mục gốc.
3. Kiểm tra web `game-viet` và PostgreSQL `game-viet-db` đều dùng gói **Free** tại Singapore rồi chọn **Deploy Blueprint**.
4. Khi web chuyển sang **Live**, mở địa chỉ Render cấp. Kiểm tra `/up` và thử đăng ký, đăng nhập, tạo phòng.

[Blueprint](https://render.com/docs/infrastructure-as-code) tự sinh `APP_KEY` và cấp `DB_URL` qua mạng nội bộ. Container lấy địa chỉ HTTPS từ `RENDER_EXTERNAL_URL`, chạy migration khi khởi động và chạy lịch Laravel cùng web. Khi dùng tên miền riêng, đặt `APP_URL` thành URL HTTPS của tên miền đó.

PostgreSQL trên Render và MiniServer đều dùng tên `gameviet_schema` và lưu dữ liệu độc lập. Giữ nguyên `APP_KEY` khi triển khai lại và không đưa tệp `.env` lên GitHub.

### Máy đấu cờ

Docker tự khởi động một tiến trình Node dùng chung cho cờ vua và cờ tướng. Trong log, `chess engine ready` và `xiangqi engine ready` báo hai bộ máy đã tải xong. PHP kiểm tra tính hợp lệ của nước đi và tự tính khi tiến trình đang bận hoặc khởi động lại.

Để dùng cùng chế độ ở local, đặt `GAME_ENGINE_SOCKET` trong `.env` thành đường dẫn tuyệt đối tới `storage/framework/board-engines.sock`. Từ thư mục dự án, chạy `GAME_ENGINE_SOCKET="$PWD/storage/framework/board-engines.sock" node --optimize-for-size scripts/board-engines.cjs` bằng cùng người dùng với PHP. Nếu bỏ trống biến này, local vẫn khởi chạy máy cờ riêng theo từng lượt.

## Giới hạn cần lưu ý

- [Render Free](https://render.com/docs/free) cho phép một PostgreSQL Free hoạt động trong mỗi workspace. **Database hết hạn sau 30 ngày**. Hãy sao lưu và chuyển dữ liệu trước hạn nếu cần giữ tài khoản và số dư Vietcoin.
- Sau 15 phút không có truy cập, web ngủ. Lịch dọn phòng, đối soát và thu nợ tạm dừng đến khi web chạy lại.
- Mặc định `MAIL_MAILER=array` nên hệ thống chưa gửi email xác minh hay đặt lại mật khẩu. Cần cấu hình dịch vụ gửi mail qua API để dùng các chức năng này.
