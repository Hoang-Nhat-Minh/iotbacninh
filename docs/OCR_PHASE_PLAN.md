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
