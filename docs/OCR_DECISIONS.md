# Ghi chép quyết định kỹ thuật — Phân hệ OCR (`/labeler/ocr`)

## 1. Tách riêng repo Python `ocr_service`
- Theo chỉ đạo của chủ dự án, `iotbacninh` chỉ chứa mã nguồn **PHP/Laravel**, tài liệu tích hợp (`docs/`) và test Laravel (`tests/`). Toàn bộ dịch vụ Python (`ocr_service`) nằm ở repository độc lập và giao tiếp qua HTTP nội bộ (`services.ocr`) + `X-OCR-Token`.
- Lợi ích: giữ quy trình deploy của `iotbacninh` (`.github/workflows/deploy.yml`: `composer install`, `migrate --force`, `optimize`) gọn nhẹ, không pha trộn dependency Python vào repo Laravel.

## 2. Xử lý collation `utf8mb4_bin` và `LONGBLOB` an toàn theo driver DB
- Trên MySQL/MariaDB, các cột `code` (`label_ocr_forms`), `value`/`ocr_text` (`label_ocr_fields`), `old_value`/`new_value` (`label_ocr_field_events`), và `text` (`label_ocr_results`) sử dụng `utf8mb4_bin` để phân biệt dấu tiếng Việt chính xác (ví dụ `"bui"` ≠ `"bụi"`), còn các cột tìm kiếm (`location`, `surveyor`) giữ `utf8mb4_unicode_ci`.
- Cột `update` của bảng `label_ocr_ydoc_updates` được `ALTER TABLE ... MODIFY \`update\` LONGBLOB NOT NULL` khi driver là `mysql`/`mariadb`.
- Khi chạy test trên SQLite (hoặc driver không phải MySQL), migration tự động bỏ qua `collation('utf8mb4_bin')` và `ALTER TABLE LONGBLOB` để tương thích đa môi trường.

## 3. Chuẩn hóa Unicode NFC tập trung
- Tạo `App\Support\UnicodeNormalizer::nfc()` và trait `NormalizesUnicodeAttributes` áp dụng tự động trên các trường văn bản/mã phiếu của Eloquent models.
- Khi `ext-intl` chưa được bật trên một môi trường CLI cục bộ, helper trả nguyên chuỗi UTF-8 thay vì crash; tài liệu `docs/OCR_MODULE.md` ghi rõ yêu cầu bật `ext-intl` trên production VPS.

## 4. Tương thích `CheckRole` và `UserFactory` trong test
- `App\Http\Middleware\CheckRole` trả JSON `403` cho request `expectsJson()` và `redirect()->back()` cho request HTML thông thường. Feature test kiểm tra hành vi phân quyền sử dụng `getJson`/`postJson` cho các assertion `403`.
- `Database\Factories\UserFactory` của repo hiện tại thiếu cột `role_id`, `username`, `phone` vốn bắt buộc ở bảng `users`, nên `OcrPhase0IntegrationTest` tạo user test trực tiếp bằng `Role::firstOrCreate` + `User::create` để không sửa file factory có sẵn ngoài phạm vi cho phép.

## 5. Queue OCR & liên kết DS5/DS6
- `config/queue.php` giữ mặc định `retry_after = (int) env('DB_QUEUE_RETRY_AFTER', 90)` để tương thích ngược tuyệt đối với hệ thống đang chạy; trên môi trường bật OCR khuyến nghị đặt `DB_QUEUE_RETRY_AFTER=360` (lớn hơn timeout worker `--timeout=300`) và chạy worker riêng `--queue=ocr` với `-d memory_limit=512M` để tránh job lớn (LlamaParse) bị chạy lặp hoặc OOM.
- Bảng `label_ocr_forms` giữ cột `linked_form_id` theo đặc tả; đồng thời vì 1 tờ DS5/DS6 liên kết tới 15 phiếu B3/B4 theo cột `ma_phieu`, liên kết chi tiết từng dòng danh sách sẽ đối chiếu theo `template_id` (`b3`/`b4`) + `code` (`B3-01`..`B3-15` / `B4-01`..`B4-15`).

## 6. Tách nút Lưu với thẩm quyền Duyệt (`OcrPermissionService::canApprove`)
- **Phân quyền duyệt:** Chỉ tài khoản vai trò `admin` (người có thẩm quyền / chuyên gia duyệt) mới được phép duyệt ô hoặc duyệt cả trang (`POST .../fields/{id}` với `status=approved`, `POST .../pages/{n}/approve`) và được phép vừa sửa vừa duyệt trực tiếp (khi `OCR_CROSS_REVIEW=false`). Tài khoản `manager` chỉ được phép sửa và lưu bản nháp (`status=edited`, bị chặn `403` nếu gửi yêu cầu duyệt).
- **Sửa lại ô đã duyệt:** Tài khoản `manager` vẫn được phép sửa lại một ô đã duyệt; khi nội dung thay đổi, trường tự động chuyển về `status=edited` (`Đã sửa · Chờ duyệt`), xoá `reviewed_by`/`reviewed_at` và đưa trạng thái phiếu về `ready` để `admin` duyệt lại.
- **Bảo vệ dữ liệu & tinh gọn giao diện nhập liệu:** Hệ thống tự động lưu nháp (debounce 1,2s + khi rời ô / chuyển trang / đổi bộ lọc + cảnh báo `beforeunload` + phím `Ctrl+S`), gộp trạng thái lưu trên thanh công cụ thành 1 chỉ báo sống kiểu Google Docs (chỉ bật nút `Lưu lại` khi có lỗi mạng). Bỏ nút `Lưu` và `OCR lại` thừa trên từng thẻ trường (vẫn giữ `OCR lại trang` và `Quét vùng`), để chân thẻ chỉ còn đúng thứ bậc hành động: `Báo nghi vấn` (phụ) và `Duyệt` (chính, chỉ `admin`).
- **Đánh dấu nghi vấn chờ chuyên gia (`OcrMarkController`):** Mỗi thẻ trường có nút 1-click `Báo nghi vấn` (gắn dấu Đỏ + ghi chú, đổi phiếu sang `needs_review` và chặn xuất mặc định). `manager` được tạo dấu Đỏ và trả lời trao đổi, nhưng chỉ `admin` (`canApprove`) mới có quyền đóng (`Xong`/`resolve`) hoặc xóa (`destroy`) dấu Đỏ.

## 7. Xác thực cấu trúc ZIP cho `.docx` và tự dựng biểu mẫu động khi OCR Tự Do (Freeform)
- **Xác thực `.docx` thay cho `mimes:docx` (`OcrDynamicFormParser::isValidDocxArchive`):** PHP `finfo` (`libmagic`) thường phân loại các file `.docx` hợp lệ do `python-docx` (bao gồm chính file `.docx` xuất ra từ hệ thống như `phieu-21-v2.docx`), LibreOffice hoặc Google Docs là `application/octet-stream` hoặc `application/zip`, khiến rule `mimes:docx` từ chối oan với lỗi 422. Controller nay kiểm tra đuôi `.docx` kết hợp mở gói `ZipArchive` xác minh có `word/document.xml` (chống zip-bomb giới hạn số entry/dung lượng và chặn `<!DOCTYPE`/`<!ENTITY` chống XXE), đồng thời có bộ phân tích XML cục bộ để trích được cả phiếu đã điền (`Nhãn: Giá trị`) và bảng biểu mà không phụ thuộc LibreOffice.
- **Tự động tạo biểu mẫu cấu trúc cho Freeform (`meta.auto_schema` + `OcrFormStatusService::hydrateDynamicTemplate`):** Khi chạy OCR ở chế độ `freeform`, `ProcessOcrPage` dùng `OcrDynamicFormParser::extractStructuredPage()` phân tích văn bản/Markdown + word grounding trả về từ `ocr_service` thành các trường có cấu trúc (tiêu đề, `Nhãn: Giá trị`, câu hỏi `Câu N`, nhóm ô tick `checkbox_group`/`checkbox_other` đã đánh dấu sẵn, bảng `table` tách từng ô) kèm tọa độ `bbox_norm` cho từng trường để đối chiếu trên Konva và che PII an toàn (`OcrPageImageController` không bị 503). Schema được lưu cục bộ trong `label_ocr_forms.meta.auto_schema` (không làm rác bảng `label_ocr_templates` toàn cục) và được nạp động như một `LabelOcrTemplate` tạm trong bộ nhớ; quản trị viên có thể bấm **Lưu thành mẫu** khi muốn tái sử dụng cho nhiều phiếu về sau.
- **Tương thích Re-OCR trên phiếu Freeform có cấu trúc:** Khi chạy `POST /labeler/ocr/forms/{form}/reocr` cho phiếu Freeform đã có `auto_schema`, Laravel gửi `template_id = 'freeform_structured'` cùng danh sách trường và `bbox` sang `/v1/ocr` để `ocr_service` trích lại đúng từng trường thay vì đổ cả trang markdown vào mọi ô.
