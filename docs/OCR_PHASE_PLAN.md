# Kế hoạch triển khai OCR theo nhánh

Các nhánh kế thừa nhau theo thứ tự dưới đây. Mốc `feature/ocr-phase-1-baseline` giữ pipeline, màn hình đối soát và 30 test đã có. Repo dịch vụ `iotbacninh-docker-test` có nhánh cùng tên để ghép đúng mã hai phía.

| Phase | Branch | Việc cần làm | Cách nghiệm thu |
|---|---|---|---|
| 2 | `feature/ocr-phase-2-collaboration` | Cấp token theo phiếu, đồng bộ Yjs theo trường, hiện người đang gõ và lưu lịch sử theo tài khoản | Hai phiên cùng sửa một ô, tắt kết nối một phiên rồi nối lại. Kiểm tra nội dung hai bên, người sửa và quyền PII. |
| 3 | `feature/ocr-phase-3-history` | Hiện nhật ký, lọc theo người hoặc trường, so sánh và khôi phục. Cho phép bật duyệt chéo. | Người sửa bị chặn tự duyệt khi bật duyệt chéo. Khôi phục tạo sự kiện mới và đưa trường về chờ duyệt lại. |
| 4 | `feature/ocr-phase-4-export` | Xuất Word, Excel, Markdown, JSON, ZIP huấn luyện; tạo bản chụp và nạp tri thức theo phần. | Mở lại các file sinh từ sáu mẫu. Kiểm tra ô tick, cột ký nhận, nhãn ảnh, che PII và nạp lại vào cùng kho. |
| 5 | `feature/ocr-phase-5-templates` | Vẽ và kéo khung trên ảnh tham chiếu, lưu phiên bản mới, nhập Markdown thành phiếu để đối soát. | Kiểm tra tọa độ sau lưu, từ chối chỉnh phiên bản cũ và nhập lại phiếu Markdown nhiều dòng. |

## Môi trường kiểm tra

Chạy PHPUnit trong container PHP của bộ Docker OCR, với `APP_ENV=testing`, `DB_DATABASE=iotbacninh_testing` và đường dẫn cache cấu hình riêng. Bộ test dùng `RefreshDatabase`. Kiểm tra file thật từ thư mục dịch vụ bằng `python test_ocr_exports.py` sau khi cài thư viện trong `Dockerfile.ocr` và đặt `TEMPLATES_DIR` trỏ đến sáu thư mục mẫu. Dữ liệu quét, cache provider, cấu hình bí mật và DB vận hành nằm ngoài Git.

## Kết quả nghiệm thu trên từng nhánh

| Nhánh Laravel | Test OCR đạt | Assertions |
|---|---:|---:|
| Phase 2 | 31/31 | 417 |
| Phase 3 | 32/32 | 429 |
| Phase 4 | 33/33 | 437 |
| Phase 5 | 35/35 | 458 |

Từng bộ test chạy từ bản trích riêng của commit tương ứng trên MySQL `iotbacninh_testing`. PHPUnit 10 báo một deprecation. Bài thử hai phiên Brave xác nhận gõ chung, ngắt rồi nối WebSocket và ghi đúng hai người sửa. Bài thử HTTP Python mở lại sáu file Word bằng python-docx, kiểm tra ô tick và ô họ tên danh sách, số sheet Excel và ảnh cắt khớp hai dòng trong JSONL. Bố cục khi in trong Microsoft Word cần được kiểm tra riêng.

## Kiểm tra bản tích hợp local ngày 26/11/2026

Trên nhánh phase 5, Brave đăng nhập thành công qua `/labeler/login`, mở được danh sách phiếu, ảnh mẫu trên canvas, trang xuất và lịch sử đối soát. WebSocket xác thực thành công khi mở phiếu. Bộ test Laravel chạy lại trên DB kiểm thử đạt 35/35 với 458 assertions.

Để kiểm tra bản in, gửi dữ liệu giả qua API xuất Word đang chạy, rồi dùng LibreOffice chuyển cả mẫu gốc và file đã điền sang PDF. Cả sáu file đã điền đều chứa câu trả lời thử và giữ số trang của mẫu gốc khi in bằng cùng phiên bản LibreOffice. Số trang lần lượt là B1 (7), B2 (8), B3 (6), B4 (7), DS5_B3 (2) và DS6_B4 (3). Kết quả này áp dụng cho dữ liệu thử ngắn.
