# Mockup giao diện phân hệ OCR (`docs/ocr_ui/`)

Mỗi màn hình có 2 file: `.html` (mã nguồn tĩnh `1440×960`, mở bằng trình duyệt) và `.png` (ảnh chụp `1440×960`).

**Cách đọc mockup**
- Phần trên cùng của mỗi file ("CẢNH 0x · …", tiêu đề lớn, mô tả) là **lời dẫn storyboard**, không phải giao diện thật.
- Khung trắng bo góc bên dưới là **giao diện tham chiếu** đặt bên trong `layouts/labeler` (sidebar trái + header) với màu nhấn chính `#4F46E5` (`--labeler-primary`).
- Dữ liệu hiển thị trong mockup là dữ liệu minh hoạ; dữ liệu thật đọc từ MySQL (`label_ocr_*`).

| File | Màn hình / Sơ đồ | Route thực tế | Trạng thái |
|---|---|---|---|
| `00_pipeline` | Sơ đồ luồng xử lý tổng thể (`bbox_norm`, 3 provider, cache SHA-256) | – | Kiến trúc hiện tại |
| `01_mau_phieu` | Quản lý loại phiếu, nhập `.docx` XML thuần, gán model mặc định & xem chi tiết | `/labeler/ocr/templates`, `/labeler/ocr/templates/{id}` | Đã triển khai (kéo khung bbox trên ảnh: Phase 5) |
| `02_danh_sach_tai_len` | Danh sách phiếu, tiến độ realtime, chọn mặc định & tải lên | `/labeler/ocr` | Đã triển khai |
| `03_doi_soat` | **Màn hình đối soát chính** (Konva + Quill + Split.js + OCR lại + so sánh model) | `/labeler/ocr/forms/{form}` | Đã triển khai |
| `04_lien_ket_2_chieu` | Liên kết 2 chiều `bbox_norm` & `Quét vùng` → `OCR vùng này` | `/labeler/ocr/forms/{form}` | Đã triển khai |
| `05_highlight_danh_dau` | Thanh chọn màu nổi (4 màu + OCR vùng khoanh), bình luận, bản đồ dấu | `/labeler/ocr/forms/{form}` | Đã triển khai |
| `06_lam_viec_nhom` | Cộng tác nhiều người thời gian thực (Yjs / WebSocket) | – | Lộ trình Phase 2 (chưa triển khai) |
| `07_lich_su` | Dòng thời gian chỉnh sửa & bản chụp snapshot | – | Lộ trình Phase 3 (DB `label_ocr_field_events` đã ghi) |
| `08_xuat_file` | Xuất dữ liệu đa định dạng & đẩy RAG Knowledge Base | `/labeler/ocr/export` | Đã có trang xem trước PII-safe; API xuất thuộc Phase 4 |
| `09_kien_truc` | Sơ đồ kiến trúc Laravel 10 + MySQL 8 + Python OCR service (`127.0.0.1:9060`) | – | Kiến trúc hiện tại |

**Các màn hình đã triển khai bổ sung (chưa có cảnh mockup riêng):**
- **Quản trị mô hình OCR** (`/labeler/ocr/models`, chỉ admin): health check, verify 0 credit, test thử, công tắc Online, giới hạn tốc độ & dự phòng local.
- **Đối soát danh sách ký nhận DS5/DS6** (`/labeler/ocr/forms/{form}` với `kind = 'roster'`): bảng 15 dòng liên kết phiếu B3/B4 cùng tổng tự tính, chỉ mở với admin hoặc `label_ocr_pii_viewers`.
- **Chế độ OCR tự do (`freeform`)** & **Tạo/sửa câu hỏi tuỳ biến** (`/labeler/ocr/templates`).
