# Test case OCR

## Kiểm tra nhận dạng trên phiếu mẫu

Dùng [phiếu QA-0007](../tests/Fixtures/Ocr/phieu-qa-0007.pdf). File chứa hai ảnh 150 DPI, mỗi trang một ảnh. Toàn bộ nội dung là dữ liệu giả.

**OCR-QA-01 · Đọc đúng tiếng Việt và số trên hai trang**

1. Trong môi trường kiểm thử, vào **Phiếu khảo sát** bằng tài khoản có quyền upload. Chọn **OCR tự do**, chọn mô hình cần đánh giá và tải PDF lên.
2. Đợi job hoàn tất. Mở phiếu, lần lượt chọn trang 1 và 2. Ghi lại tên mô hình và bản OCR gốc trước khi sửa.
3. Đối chiếu từng giá trị dưới đây với kết quả trên đúng trang. Bỏ qua khác biệt trình bày như in đậm hoặc xuống dòng. Giữ nguyên dấu tiếng Việt, dấu câu, dấu phẩy thập phân và số 0 đầu giá trị.

| Trang | Nhãn trên ảnh | Giá trị kỳ vọng |
|---|---|---|
| 1 | Mã phiếu | QA-0007 |
| 1 | Ngày khảo sát | 27/11/2026 |
| 1 | Giống vải | Vải thiều |
| 1 | Sản lượng | 12,5 kg |
| 2 | Mã lô | BN-0062 |
| 2 | Tỷ lệ quả chín | 85% |
| 2 | Ghi chú | Quả đỏ đều, vỏ mỏng. |
| 2 | Đợt thu hoạch | 02 |

**Tiêu chí đạt cho file mẫu:** có hai trang đúng thứ tự và khớp 8/8 giá trị. Nếu có sai lệch, ghi trang, nhãn, giá trị thực tế và giá trị kỳ vọng. Kết quả trên một phiếu chỉ đại diện cho mẫu đó.

## Nghiệm thu trên giao diện

| Mã | Chuẩn bị | Thao tác | Kết quả kỳ vọng |
|---|---|---|---|
| OCR-QA-02 | Hai tài khoản mở cùng một trường văn bản, WebSocket đã kết nối | Cả hai đặt con trỏ cuối trường. Một bên gõ “đỏ”, bên kia gõ “ngọt”. Ngắt mạng phiên thứ nhất, nhập thêm “chín” rồi kết nối lại. | Hai phiên hội tụ về cùng nội dung, mỗi phần vừa nhập xuất hiện đúng một lần. Tải lại phiếu vẫn thấy nội dung đó. Lịch sử ghi đúng hai người sửa. |
| OCR-QA-03 | Bật duyệt chéo, có người sửa A và người duyệt B | A sửa và lưu một trường. A thử duyệt trường đó, sau đó B duyệt. Mở lịch sử và khôi phục bản trước lần sửa. | A bị chặn tự duyệt. B duyệt thành công. Sau khôi phục, giá trị khớp bản đã chọn, trường cần duyệt lại và có sự kiện khôi phục. |
| OCR-QA-04 | Trong một đợt có hai phiếu đã duyệt hết trường. Gắn dấu đỏ vào phiếu thứ hai. Có thêm một phiếu đã duyệt ở đợt khác. | Xuất JSON theo đợt với **Chỉ lấy phiếu không còn dấu đỏ**. Đóng dấu đỏ rồi xuất lại. | Lần đầu chỉ có phiếu thứ nhất. Lần sau ZIP có hai JSON của đúng đợt, bản chụp phiếu thứ nhất tăng một phiên bản. |
| OCR-QA-05 | Admin mở mẫu có phiếu cũ đã xử lý | Chọn trường, vẽ hoặc kéo khung rồi lưu. Mở lại mẫu mới và mở phiếu cũ. | Mẫu mới giữ khung vừa lưu. Phiếu cũ vẫn gắn phiên bản trước và tọa độ trước khi sửa. |
| OCR-QA-06 | Có Markdown xuất từ một phiếu theo mẫu, gồm một trường tiếng Việt nhiều dòng | Vào đúng phiên bản mẫu và nhập Markdown. Thử lại sau khi nhân đôi một khối `ocr-field` cùng mã trong file. | File hợp lệ tạo phiếu mới với nội dung nhiều dòng. File lặp mã bị từ chối và số phiếu không tăng. |

**OCR-QA-07 · Chọn B1 nhưng tải ảnh phiếu B2**

1. Chuẩn bị hai ảnh rõ nét của trang đầu mẫu B1 và B2, có tiêu đề nhận biết được trên ảnh. Đặt tên trung tính như `scan-01.png` và `scan-02.png`.
2. Chọn mẫu B1 và tải ảnh B1. Mở trang đối soát, kiểm tra trang gắn với B1 và không có cảnh báo sai mẫu.
3. Tạo phiếu mới, vẫn chọn B1 và cùng mô hình OCR, rồi tải ảnh B2. Ghi lại mẫu hiển thị, cảnh báo (nếu có) và trạng thái trang sau khi xử lý.

**Tiêu chí nghiệm thu đề xuất.** Với ảnh B2, người dùng được báo nội dung khác mẫu B1 đã chọn và được yêu cầu xác nhận hoặc gán lại mẫu trước khi duyệt.

**Trạng thái.** Đây là ca thủ công, chưa chạy trên giao diện. Theo mã dịch vụ hiện tại, OCR dùng mẫu đã chọn và trả `needs_assignment=false` cho trang đã xử lý. Chưa có bước đối chiếu loại phiếu trong ảnh với mẫu đã chọn.

## Hồi quy tự động

Các ca sau dùng chung dữ liệu mẫu B1 của [OcrPhasesIntegrationTest.php](../tests/Feature/Ocr/OcrPhasesIntegrationTest.php). Mỗi dòng mô tả một lần chạy PHPUnit.

| Ca | Dữ liệu hoặc thao tác | Kết quả được xác nhận |
|---|---|---|
| Upload hỗn hợp | Một PNG hợp lệ và một tệp văn bản trong cùng đợt | HTTP 422 trỏ đúng tệp thứ hai. Không tạo batch, phiếu, file lưu hoặc job. |
| Phiên cộng tác cũ | Gửi chỉnh sửa, khôi phục bản OCR rồi gửi lại với revision cũ | HTTP 409. Giá trị khôi phục được giữ, phiên bản hiện hành đổi và không phát sinh sự kiện sửa thừa. |
| Khôi phục snapshot có PII | Admin xuất bản chụp có trường thường và trường cá nhân. Manager thiếu quyền PII thử khôi phục, sau đó admin khôi phục. | Lần của manager trả 403 và hoàn tác cả trường thường. Lần của admin phục hồi nội dung, xóa người/thời điểm duyệt và ghi lịch sử. |
| Phạm vi xuất và dấu đỏ | Xuất theo đợt trước và sau khi đóng dấu đỏ | Kiểm tra ID phiếu, danh sách trường và số phiên bản trong chính các JSON tải về. Phiếu ngoài đợt không có bản chụp. |
| Markdown lặp mã | Một trường hợp lệ, tiếp theo là cùng mã lần nữa | HTTP 422. Không lưu phiếu, trang, trường hoặc sự kiện dở dang. |
| Markdown có mã lạ | Một trường hợp lệ, tiếp theo là mã ngoài mẫu | HTTP 422. Toàn bộ lần nhập được hoàn tác. |
| Markdown có PII | Manager thiếu quyền nhập trường thường rồi đến trường cá nhân | HTTP 403. Toàn bộ lần nhập được hoàn tác. |
| Markdown sai phiên bản | Mẫu đang mở là 1.0, file khai báo 2.0 | HTTP 422. Số bản ghi giữ nguyên. |
| Tải ảnh tham chiếu từ phiên bản cũ | Lưu ảnh PNG mới rồi gửi ảnh khác từ phiên bản mẫu cũ | HTTP 409 cho lần thứ hai. Kho riêng chỉ giữ ảnh đã công bố, API trả đúng byte PNG, mẫu cũ vẫn giữ cấu hình cũ. |

Chạy lại bộ Laravel từ thư mục dự án bằng `../iotbacninh-docker-test/run-phase1-tests.sh`. Script kiểm tra đích DB là `iotbacninh_testing` trước khi chạy toàn bộ `tests/Feature/Ocr`, gồm cả các phase sau.

Ngày 27/11/2026, bộ Laravel đạt **44/44 test, 538 assertions** trên MySQL kiểm thử. PHPUnit 10.5.64 báo một cảnh báo về phiên bản schema của `phpunit.xml`. Ca OCR-QA-01 cần chạy với mô hình muốn đánh giá để có điểm nhận dạng.
