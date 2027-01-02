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

Đăng nhập bằng email hoặc tên quản trị và vào `/admin` để tra cứu, khóa, mở khóa hoặc chuyển Vietcoin cho người chơi.

### Vốn của máy

Bot kế toán cấp đúng **5 cọc** từ ví quản trị cho mỗi máy khi vào bàn có cược. Máy giữ số còn lại cùng tiền thắng qua các ván và chỉ được dùng quỹ của bàn này. Kế toán không cấp thêm giữa ván. Khi quỹ không đủ 1 cọc, kế toán thu phần dư rồi cấp quỹ riêng cho máy mới vào thay từ ván sau. Đổi mức cọc sẽ tất toán quỹ cũ trước khi cấp quỹ theo mức mới. Cờ vua, cờ tướng và bi-a giữ một lần mức cược cho mỗi ván.

| Xếp loại                   | Hạn mức một máy trên tất cả các bàn |
| -------------------------- | ----------------------------------: |
| Cần cải thiện              |                                0,5% |
| Đang đánh giá hoặc ổn định |                                  1% |
| Giỏi                       |                                  2% |
| Cao thủ                    |                                  4% |

Vốn để tính hạn mức gồm số dư khả dụng của quản trị viên sau khoản dành trả nợ và phần vốn gốc có thể thu hồi ở các bàn. Lãi chưa thu không làm tăng hạn mức. Tại mỗi bàn, kế toán tính vào hạn mức số lớn hơn giữa vốn gốc còn lại và số đang giữ cược. Nếu vượt hạn mức, hệ thống dừng cấp trước khi trừ tiền người chơi. Vẫn có thể chơi thử với cọc 0.

Khi người chơi thoát, đổi bàn hoặc chuyển sang chơi thử, kế toán thu vốn còn lại và ghi lãi riêng. Phòng online còn người chơi sẽ quyết toán ván đang chơi trước khi thu. Khi đấu máy, tab đang hiển thị gửi tín hiệu mỗi 20 giây. Máy chủ quyết toán khi mất tín hiệu 90 giây. Với ván cũ có hạn 24 giờ và đã mở ít nhất 5 phút, nếu không còn phiên nào chứa mã ván hoạt động trong 5 phút qua, máy chủ đặt hạn chờ cuối 90 giây. Quỹ giữa hai ván hết hạn sau 5 phút. Tác vụ `vietcoin:collect-bots` chạy mỗi phút. Ván còn giữ cược tuân theo thời gian hết hạn hiện có của ván đấu hoặc phòng. Khoản đã giữ trực tiếp từ ví quản trị trước khi nâng cấp xuất hiện riêng ở **Cọc ván cũ chờ quyết toán**. Hệ thống quyết toán theo trạng thái ván đã lưu, bao gồm cược tất tay.

Trang quản trị hiển thị riêng **Lãi đã thu** và **Lỗ đã chốt** từ khi mỗi bot có quỹ riêng. Lãi là tiền vượt vốn đã chuyển về ví khi đóng bàn. Lỗ là vốn đã cấp mà bot không trả lại được. Ở bàn còn mở, hệ thống cộng số dư quỹ với tiền đang cược rồi so với vốn đã cấp cho từng bot tại từng bàn. Phần vượt vốn được cộng vào **Tạm lãi**, phần thiếu vào **Tạm lỗ**. Một bot có thể có cả hai khoản ở hai bàn khác nhau. Khi bot trả tiền về ví, kết quả của bàn đó chuyển sang phần đã chốt.

Trong mục **Bot**, chọn trò chơi để xem chi tiết từng bot và hạn mức. Chọn **Giao dịch** của bot hoặc vào **Sổ giao dịch** tại `/admin/giao-dich` để xem bút toán ví và quỹ máy. Tra theo mã ván, mã quỹ, mã giao dịch, tên, ID hoặc số tài khoản. Lọc riêng giải ngân và trả nợ, mở chi tiết để đối chiếu hai bên và số dư trước, sau. Khi tài khoản đóng từ bản này, sổ kế toán giữ bút toán kèm ID cũ để đối soát.

Trang quản trị và sổ giao dịch tự cập nhật khi PostgreSQL báo có thay đổi đã được ghi nhận. Kênh thông báo chỉ gửi tín hiệu tải lại. Máy chủ kiểm tra lại quyền khi trả dữ liệu. Mỗi máy chủ chỉ giữ một kết nối trực tiếp cho admin để dành tài nguyên cho các ván đang chơi. Tab khác hoặc máy chủ PHP một luồng tự kiểm tra mỗi 3 giây. Khi tab bị ẩn, trang dừng cập nhật và sẽ đồng bộ ngay khi mở lại.

## Bàn Liêng

Liêng chỉ chơi **Theo ví**. Người chơi dùng số dư khả dụng. Mỗi máy dùng số tiền riêng đã được kế toán giữ cho ván đó, trong hạn mức chung của máy ở tất cả các bàn. Người chơi có thể kéo từng lá để nặn bài, chạm để lật hoặc chọn **Mở hết**. Cách xem bài chỉ ảnh hưởng giao diện của chính người chơi.

Máy Liêng chỉ dùng bài của mình và thông tin công khai trên bàn. Qua các ván liên tiếp cùng mức cọc, máy ước tính mức độ thường xuyên từng người tất tay để tố. Tất tay vì vừa đủ cọc hoặc chỉ đủ theo cược không được tính là tố. Thói quen cũ giảm dần ảnh hưởng khi người chơi đổi cách đánh. Khi rời bàn hoặc đổi cọc, chỉ số này được đặt lại. Máy không lưu lịch sử bài đối thủ.

Khi thiếu cọc tại phòng Liêng hoặc Phỏm, vào **Menu → Vay tiền** để chọn người cho vay và nhập số Vietcoin. Chủ phòng cũng có thể đề nghị một số tiền tùy chọn. Hai bên phải đồng ý trước khi chuyển. Nếu số tiền còn thiếu thay đổi, đề nghị cũ mất hiệu lực. Sau khi giải ngân, người vay phải xác nhận sẵn sàng trước khi bàn chia tiếp. Ở Liêng, nếu toàn bộ số dư chỉ vừa đủ cọc thì người chơi sẽ tất tay khi bắt đầu ván.

## Bàn Phỏm

Mở `/game-online/phom` để đấu với 3 máy hoặc vào `/game-online/phom/phong` để lập bàn từ 2 đến 4 ghế. Bàn online yêu cầu đăng nhập. Bàn 2 người đánh 17 lượt mỗi người, bàn 4 người đánh 4 lượt. Ở bàn 3 người, sau 8 lượt mỗi người, nếu còn đủ lá cho cả bàn thì đánh lượt 9. Máy chủ kiểm tra từng lá ăn thuộc một phỏm riêng và tự hạ ở lượt cuối. Bài rác chỉ tính trên tay của từng người, không gửi sang phỏm khác. Khi bằng điểm, người hạ trước xếp trên. Người chơi có 25 giây cho mỗi thao tác online và 90 giây để kết nối lại.

Người chơi cần đủ 1 cọc khi vào ván. Chia bài không trừ tiền. Người đánh chuyển ngay cho người ăn 1, 2 hoặc 3 cọc theo thứ tự lá ăn của người nhận trong ván. Ăn chốt thêm 1 cọc. Nếu bàn 3 người không đủ bài cho lượt 9, hệ thống ghi thêm khoản chốt của lượt 8 khi xác định kết thúc. Hạng và các khoản phạt khác tính khi ván kết thúc. Mỗi khoản được ghi riêng cho hai bên, giới hạn theo số dư khả dụng và không tự tạo dư nợ. Nếu tiền đền lớn hơn quỹ máy, chỉ số tiền thực có được chuyển. Bảng kết quả hiển thị cả mức tính và số đã trả. Bàn cọc 0 chỉ tính điểm.

- Hạng 2, 3, 4 trả người thắng lần lượt 1, 2, 3 cọc. Móm hoặc bỏ ván trả 4 cọc thay tiền hạng.
- Khi ù, mỗi đối thủ trả 5 cọc thay các mức trên.
- Nếu người ù đã ăn chốt hoặc ăn 3 lá của cùng một người, người cho ăn đền thay cả bàn, tối đa 15 cọc, trừ đi các khoản người đó đã trả cho người ù khi bị ăn bài.

Phỏm dùng chung hạ tầng phòng, vay và quyết toán với Liêng. Cột `game` phân biệt dữ liệu trong `lieng_rooms` và `lieng_wagers`. Không cần biến môi trường mới. Bộ kiểm thử riêng nằm ở `tests/Feature/PhomTest.php`.

## Vietcoin và phong độ máy

Ví và trang quản trị cộng tiền vào, tiền ra từ toàn bộ sao kê, bao gồm tiền giữ và hoàn cược. Các khoản cấp, giữ, quyết toán, vay, trả và chuyển tiền đi qua `VietcoinAccountant`. PostgreSQL đối chiếu số dư và các bút toán trước khi chốt giao dịch.

Trong mục **Xem 17 máy**, thành tích chỉ tính trên ván có cược đã quyết toán. Máy cờ và bi-a dùng kết quả thắng, hòa, thua. Máy Liêng và Phỏm tính theo lãi hoặc lỗ của từng ghế kể từ khi bật thống kê. Sau 10 ván, hệ thống xếp loại dựa trên thành tích so với mức kỳ vọng theo số ghế. Đây là chỉ số nội bộ. Khi phong độ giảm, máy cờ ưu tiên tìm sâu một phương án, máy bi-a tăng trọng số phòng thủ và máy Liêng ưu tiên tố thử khi những người trước đã xem bài và chưa ai tố. Máy Phỏm tăng trọng số rủi ro khi chọn lá đánh, dựa trên bài của mình và những lá công khai. Máy chỉ nhận hệ số điều chỉnh của chính mình.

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
