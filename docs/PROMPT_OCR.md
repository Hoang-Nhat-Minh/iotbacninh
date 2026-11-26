# Đặc tả kiến trúc & hướng dẫn phát triển phân hệ "Số hoá phiếu (OCR)" — `iotbacninh`

> **Trạng thái hiện tại (cập nhật theo nhánh `feature/ocr`, base `main` @ `6ebe241`):**
> - **Đã hoàn thành & kiểm thử xanh (`30/30` PHPUnit test, `404` assertions trên DB tách biệt `iotbacninh_testing` + kiểm tra bảo mật Python):** Phase 0, Phase 1, Phase 1B, Quản lý loại phiếu tuỳ biến & nhập `.docx` bằng XML thuần, Chế độ OCR tự do (`freeform`), Tiến độ realtime & mặc định upload, Khoanh vùng OCR trực tiếp trên ảnh (`Quét vùng` → `OCR vùng này`), và Gia cố bảo mật toàn diện (Auth/RBAC, IDOR, SSRF, Zip-bomb/XXE, XSS, Fail-closed PII).
> - **Các nhánh tiếp theo (xem `docs/OCR_PHASE_PLAN.md`):** Phase 2 (Cộng tác real-time Yjs/WebSocket), Phase 3 (Giao diện lịch sử & khôi phục phiên bản), Phase 4 (API sinh file `.docx`/`.xlsx`/`.md`/`.json`/training & đẩy RAG Knowledge Base), Phase 5 (Trình kéo thả khung `bbox` trực quan trên ảnh mẫu).

Phân hệ nằm trong khu vực **AI Data Labeler** tại `/labeler/ocr`, tích hợp vào hệ thống Laravel `iotbacninh` và giao tiếp HTTP nội bộ với dịch vụ OCR Python độc lập.

---

## 0. Quy tắc tích hợp & ranh giới hệ thống

**Hiện trạng stack thực tế:**
- **Laravel 10**, PHP 8.1+ (môi trường test Docker dùng PHP 8.2 với `ext-gd`, `ext-intl`, `ext-mbstring`, `ext-pdo_mysql`, `ext-openssl`, `ext-fileinfo`), MySQL 8 (`utf8mb4_unicode_ci` chung; `utf8mb4_bin` cho các cột văn bản/mã cần phân biệt dấu tiếng Việt).
- **Giao diện:** Blade + Bootstrap 5.3 + Bootstrap Icons + JS thuần (`public/js/ocr/upload.js`, `public/js/ocr/workspace.js`) + CSS riêng (`public/css/ocr.css`, tiền tố `ocr-`), màu nhấn chính `var(--labeler-primary)` (`#4f46e5`). **Không dùng React, SPA, Tailwind hay Vite/npm build.**
- **Thư viện JS tĩnh** ghim phiên bản trong `public/vendor/ocr/` (commit sẵn vào repo):
  - `konva.min.js` (Konva 9.3.16)
  - `quill.js` + `quill.snow.css` (Quill 2.0.3)
  - `split.min.js` (Split.js 1.6.5)
  - `yjs.min.js` (Yjs 13.6.27) dùng khi bật cộng tác.
- **Tách biệt sạch 2 thành phần:**
  - Repo Laravel `/home/iast/Documents/iotbacninh` (nhánh `feature/ocr`): **0 file `.py` hay `.docx`**.
  - Dịch vụ OCR Python độc lập ngoài repo: `/home/iast/Documents/iotbacninh-docker-test/` (`mock-ocr-service.py`, `llamaparse_client.py`, `build-templates.py`, `Dockerfile.ocr`, `docker-compose.yml`, `start-ui.sh`, `run-phase1-tests.sh`).
- **Đúng 6 file hệ thống hiện hữu của `main` được chạm (tất cả đều additive, tương thích ngược):**
  1. `routes/web.php`: thêm `require base_path('routes/labeler_ocr.php');` trong group `Route::prefix('labeler')->middleware(['auth', 'role:admin,manager'])`.
  2. `config/filesystems.php`: thêm disk `'ocr'` (`driver: local`, `root: storage_path('app/ocr')`, `visibility: private`).
  3. `config/services.php`: thêm khóa `'ocr' => [...]` (`base_url`, `token`, `timeout`, `connect_timeout`, `queue_connection`, `queue_name`, `allow_online_models`, `block_pii_online`, `low_conf_threshold`, `llama_cloud_api_key`).
  4. `config/queue.php`: đổi `'retry_after'` của kết nối `database` thành `(int) env('DB_QUEUE_RETRY_AFTER', 90)` (mặc định giữ nguyên `90`; production cần đặt `360` vì `ProcessOcrPage::$timeout = 300`).
  5. `resources/views/layouts/labeler.blade.php`: thêm nhóm sidebar `Số Hoá Phiếu (OCR)`.
  6. `.env.example`: thêm mẫu biến `OCR_*`.
  *(Cùng 1 helper dùng chung mới: `app/Support/UnicodeNormalizer.php`.)*
- **Lưu trữ riêng tư:** Ảnh tải lên, ảnh đã căn và tệp cấu hình runtime (`_settings.json`) nằm trong `storage/app/ocr/` (disk `ocr`, ngoài `public/`), phục vụ qua `OcrPageImageController` có kiểm tra quyền PII.

---

## 1. Bối cảnh & mục tiêu

- Hệ thống phục vụ số hoá phiếu khảo sát thu thập tri thức trồng vải (Bắc Ninh) gồm **6 mẫu chuẩn** (`b1`, `b2`, `b3`, `b4` và 2 danh sách ký nhận `ds5_b3`, `ds6_b4`), đồng thời hỗ trợ **mẫu tuỳ biến** (tạo mới / sửa / nhập từ `.docx` bằng XML thuần) và **chế độ OCR tự do (`freeform`)** không cần khai báo mẫu trước.
- Hỗ trợ quy trình **human-in-the-loop**: tải ảnh/PDF nhiều trang → xử lý nền qua queue `ocr` → đối soát hai khung (ảnh quét bên trái trên Konva, từng trường/bảng/checkbox bên phải trên Quill) → khoanh vùng OCR lại (`Quét vùng` → `OCR vùng này`) → đánh dấu màu & ghi chú → duyệt từng trường/cả trang → xuất dữ liệu (Phase 4).

---

## 2. Kiến trúc & công nghệ

```
Trình duyệt ──► Nginx / Web server ──► Laravel 10 (iotbacninh)
                                          ├── MySQL 8 (16 bảng label_ocr_*)
                                          ├── Private Disk 'ocr' (storage/app/ocr)
                                          ├── Queue Worker (--queue=ocr, database)
                                          │
                                          │ HTTP nội bộ + header X-OCR-Token
                                          ▼
                               Dịch vụ OCR Python (127.0.0.1:9060)
                                 ├── mock-ocr-service.py (ThreadingHTTPServer)
                                 ├── llamaparse_client.py (llama-cloud SDK)
                                 ├── ocr-cache/ (cache SHA-256 trên đĩa)
                                 └── Kết nối ra ngoài: Local VLM / Gemini / LlamaCloud
```

### 2.1 Laravel (`iotbacninh`, sở hữu toàn bộ dữ liệu & phân quyền)
- **Controllers (`App\Http\Controllers\Labeling\Ocr\*`):**
  - `OcrFormController`: danh sách phiếu, bộ lọc, thống kê trạng thái, tiến độ realtime, upload nhiều tệp (tối đa 50 tệp, 20 MB/tệp), retry, xóa đơn/hàng loạt, xóa job, lưu mặc định upload.
  - `OcrWorkspaceController`: màn hình đối soát, JSON `/data`, lưu trường (`saveField`), duyệt trang (`approvePage`), gán mẫu/trang (`assignPage`), sắp xếp trang (`reorderPages`), OCR lại toàn phiếu/trang/trường/vùng khoanh (`reocr`), áp dụng gợi ý (`applyResult`).
  - `OcrPageImageController`: phục vụ ảnh `aligned` / `original` (render trang PDF on-the-fly qua Python nếu thiếu), kiểm tra path traversal, che vùng PII bằng GD theo cơ chế **fail-closed** (`503` nếu không thể che).
  - `OcrMarkController`: tạo, bình luận, đóng/mở (`resolve`), xóa đánh dấu màu kèm kiểm tra quyền PII trên cả mẫu roster và từng trường PII.
  - `OcrTemplateController`: xem danh sách & chi tiết mẫu, đồng bộ từ Python (`/templates/sync`), nhập `.docx` XML thuần (`/templates/parse-docx`), CRUD mẫu tuỳ biến, gán mô hình mặc định theo mẫu và cho `freeform`.
  - `OcrModelController`: quản trị mô hình (Local/Online), kiểm tra health, `verify` (0 credit), `test`, bật/tắt công tắc Online toàn cục, cấu hình fallback & rate limit, gán mô hình mặc định.
  - `OcrExportController`: trang xem trước xuất dữ liệu (đã lọc theo quyền PII và che giá trị PII trong bản xem trước).
- **Services (`App\Services\Ocr\*`):** `OcrServiceClient`, `OcrServiceException`, `OcrModelService`, `OcrFormStatusService`, `OcrPermissionService`, `OcrTemplateSyncService`.
- **Queue Job (`App\Jobs\Ocr\ProcessOcrPage`):** `$tries = 3`, `$timeout = 300`, chạy trên connection `database`, `--queue=ocr` (`DB_QUEUE_RETRY_AFTER=360`, `--memory=512`), tạo `LabelOcrPage` idempotent khi retry.

### 2.2 Dịch vụ OCR Python độc lập (`mock-ocr-service.py` + `llamaparse_client.py`)
- Python 3.11+ sử dụng `ThreadingHTTPServer` (stdlib), mặc định lắng nghe `OCR_BIND_HOST=127.0.0.1` cổng `9060` (trong Docker compose đặt `OCR_BIND_HOST=0.0.0.0` nội bộ container và chỉ publish ra host tại `127.0.0.1:9060:9060`).
- Xác thực mọi request bằng header `X-OCR-Token` dùng `hmac.compare_digest`; giới hạn kích thước request `MAX_BODY_BYTES` (mặc định 45 MB, trả HTTP `413` nếu vượt).
- Thư viện sử dụng: Pillow, `opencv-python-headless`, PyMuPDF (`pymupdf`), `llama-cloud>=2.8`, và stdlib Python (`zipfile`, `xml.etree.ElementTree`, `urllib.request`, `ipaddress`, `hmac`). Không phụ thuộc LibreOffice khi vận hành hay nhập `.docx`.
- **Không ghi vào DB MySQL nghiệp vụ của Laravel.** Chỉ nhận tệp/cấu hình, chạy căn chỉnh/OCR/cache trên đĩa (`ocr-cache/`) và trả JSON hoặc ảnh PNG.
- **API nội bộ đã triển khai:**
  - `GET /v1/health`: kiểm tra trạng thái dịch vụ & thư viện (`cv2`, `tesseract`, `llama_sdk`).
  - `GET /v1/templates`: trả danh sách mẫu dựng sẵn trong `TEMPLATES_DIR`.
  - `GET /v1/templates/{id}/pages/{n}.png`: trả ảnh trang mẫu PNG.
  - `GET /v1/progress?job_ids=...`: trả tiến độ realtime từng trang (`progress`, `stage`, `pages_done`, `total_pages`).
  - `POST /v1/pdf/page`: render 1 trang PDF thành PNG 200 DPI.
  - `POST /v1/templates/parse-docx`: phân tích tệp `.docx` bằng XML thuần thành `template_schema` (không dùng LibreOffice, có chống zip-bomb & `DOCTYPE`/`ENTITY`).
  - `POST /v1/models/verify`: kiểm tra kết nối & API key tới provider (0 parse credit).
  - `POST /v1/models/test`: chạy OCR thử trên 1 ảnh crop/mẫu.
  - `POST /v1/ocr`: OCR lại theo trang, trường hoặc vùng khoanh tay (`crop_mode: manual_region`).
  - `POST /v1/process`: xử lý trọn gói ảnh/PDF (nhận inline `template_schema` hoặc `freeform`), trả ảnh `aligned_png_b64` nén JPEG q=86, `bbox_norm`, `words`, `field_bboxes`, `usage`.
- **API xuất file Phase 4:** `POST /v1/export/docx`, `POST /v1/export/xlsx`, `POST /v1/export/training`.

### 2.3 Cộng tác thời gian thực (Phase 2)
- Dịch vụ `ocr_collab.py` gộp Yjs theo trường qua WebSocket. Laravel xác thực người dùng, kiểm tra phiên bản và lưu trạng thái vào `label_ocr_ydoc_updates`.
- Khi không cấu hình WebSocket, người dùng chỉnh sửa qua cơ chế lưu tự động AJAX (`POST /labeler/ocr/forms/{form}/fields/{field}`) và ghi sự kiện từng thao tác vào `label_ocr_field_events`.

---

## 3. Mẫu phiếu (6 mẫu chuẩn + Mẫu tuỳ biến + `freeform`)

### 3.1 Danh sách 6 mẫu chuẩn (`templates/<id>/template.json` & `pages/page_N.png`)
| `template_id` | Loại (`kind`) | Đối tượng | Số trang |
|---|---|---|---:|
| `b1` | `questionnaire` | Người trồng vải | 7 |
| `b2` | `questionnaire` | Cán bộ chuyên môn | 7 |
| `b3` | `questionnaire` | Hợp tác xã | 6 |
| `b4` | `questionnaire` | Nhà khoa học, chuyên gia | 7 |
| `ds5_b3` | `roster` | Danh sách ký nhận phiếu B3 (`links_to: b3`) | 2 |
| `ds6_b4` | `roster` | Danh sách ký nhận phiếu B4 (`links_to: b4`) | 2 |

### 3.2 Mẫu tuỳ biến & chế độ `freeform` (đã triển khai)
- Admin có thể tạo/sửa/xóa loại phiếu mới ngay trên `/labeler/ocr/templates` hoặc nhập nhanh từ tệp `.docx` (`POST /labeler/ocr/templates/parse-docx` → `/v1/templates/parse-docx` đọc `word/document.xml` bằng `zipfile` + `xml.etree.ElementTree`, không cần LibreOffice).
- Khi xử lý hoặc OCR lại phiếu dùng mẫu tuỳ biến hoặc `freeform`, Laravel (`ProcessOcrPage`, `OcrWorkspaceController`) gửi kèm `template_schema` inline sang Python nên không phải sửa code khi thêm mẫu mới.
- Hỗ trợ gán mô hình OCR mặc định riêng cho từng mẫu phiếu và riêng cho chế độ `freeform` (`label_ocr_model_defaults`).
- Các kiểu trường hỗ trợ: `text_line`, `text_block`, `number`, `percent`, `money`, `date`, `phone`, `form_code`, `checkbox_group`, `checkbox_other`, `checkbox_matrix`, `table`, `signature`.

---

## 4. Pipeline xử lý phiếu thực tế

1. **Tiếp nhận (`OcrFormController::upload`):** kiểm tra `files` (1–50 tệp, `png/jpg/jpeg/webp/pdf`, ≤ 20 MB/tệp), xác định phần mở rộng an toàn bằng `guessExtension()` allowlist, lưu vào `storage/app/ocr/uploads/{batch_id}/`, tạo `LabelOcrForm` + `LabelOcrPage` + `LabelOcrJob`, đẩy `ProcessOcrPage` vào queue `ocr`.
2. **Xử lý nền (`ProcessOcrPage`):**
   - Tách trang PDF bằng PyMuPDF (200 DPI); gửi ảnh/PDF kèm `template_hint`, `template_schema` (nếu có), `model_config` và `ocr_job_id` sang Python `POST /v1/process`.
   - Python nén ảnh `aligned_png_b64` trả về dạng **JPEG quality=86**, không truyền trùng ảnh gốc khi không cần thiết để tránh tràn bộ nhớ worker (OOM kẹt 15%), PHP giải mã JSON bằng `json_decode($response->body(), true)` và chạy worker với `--memory=512`.
   - Tạo trang đa trang trong Laravel theo cơ chế **idempotent** theo `(form_id, page_no)` để an toàn khi job retry.
3. **Toạ độ gắn trực tiếp ảnh thật (`bbox_norm`):**
   - Với bản quét/PDF thật (`is_real_scan = true`), VLM / LlamaParse trả về toạ độ chuẩn hoá `[x, y, w, h]` (`0..1`) gắn trực tiếp lên ảnh đã căn (`page.meta.field_bboxes`, `bbox_source = 'scan'`), **không phụ thuộc vào bố cục LibreOffice cứng nhắc**.
   - Ảnh demo tổng hợp không phải scan thật mới fallback về `bbox` tĩnh trong schema mẫu.
4. **Tiến độ realtime:** Python cập nhật tiến độ từng trang vào bộ nhớ tiến trình; Laravel ghép qua `GET /v1/progress` vào `GET /labeler/ocr/progress` và khi tải `/labeler/ocr`.
5. **Quét vùng & OCR lại (`OcrWorkspaceController::reocr`):** Hỗ trợ OCR lại theo `form`, `page`, `field`, hoặc vùng người dùng tự khoanh trên Konva (`crop_mode = 'manual_region'`), lưu toàn bộ lịch sử gợi ý vào `label_ocr_results`, không tự ghi đè trường đã có người sửa/duyệt tay.

---

## 4A. Hệ thống mô hình OCR tinh gọn (3 provider)

`OcrModelSeeder` khởi tạo sẵn 3 mô hình chuẩn (đồng thời dọn các provider cũ `mock`, `local_python`, `google_vision`, `azure_di` nếu không còn dùng):

| Provider | Nhóm (`kind`) | Mô hình mặc định | API Key | Ghi chú vận hành |
|---|---|---|---|---|
| `local_openai` | `local` | `PaddleOCR-VL` (`http://127.0.0.1:8000/v1`) | Không bắt buộc | Bật sẵn; dùng cho VLM/OCR tự host (vLLM, Ollama, LM Studio) và fallback PII. |
| `openai_compatible` | `online` | `gemini-3.8-flash` (`https://generativelanguage.googleapis.com/v1beta/openai`) | Bắt buộc | Tương thích OpenAI Chat Completions (Gemini, OpenAI, OpenRouter…). |
| `llamaparse` | `online` | `tier: agentic` (`https://api.cloud.llamaindex.ai`) | Bắt buộc (hoặc env `LLAMA_CLOUD_API_KEY` cho host chính thức) | Gọi qua `llama-cloud` SDK + REST fallback; tự tra lịch sử LlamaCloud theo SHA-256 (`external_file_id`, `files.list`, `parsing.list`, `parsing.get`) để tái sử dụng kết quả với **0 credit**. |

**Quản trị & bảo vệ mô hình (`/labeler/ocr/models`, chỉ admin):**
- Mã hóa `secret` bằng cast `'encrypted'` (`APP_KEY`), ẩn khỏi JSON (`$hidden`), chỉ hiển thị `••••XXXX` trên UI, che secret trong mọi thông báo lỗi.
- Công tắc chung **Cho phép dùng mô hình Online** lưu trong `storage/app/ocr/_settings.json`.
- Hỗ trợ kiểm tra kết nối (`verify` 0 credit), chạy thử (`test`), so sánh nhiều mô hình cạnh nhau trên màn hình đối soát, giới hạn lượt gọi/phút (`rate_limit_per_min`), đếm lượt dùng theo ngày (`label_ocr_usage`), và mô hình local dự phòng (`fallback_model_id`).

---

## 5. Màn hình & tính năng (`/labeler/ocr`)

### 5.0 Giao diện tham chiếu (`docs/ocr_ui/`)
- Bố cục bám sát các mockup trong `docs/ocr_ui/`, đặt trong `layouts/labeler` (sidebar trái + header), màu nhấn chính `--labeler-primary` (`#4f46e5`), font Be Vietnam Pro.
- Mục sidebar **Số Hoá Phiếu (OCR)** gồm:
  - **Phiếu khảo sát** → `/labeler/ocr` (`admin,manager`)
  - **Mẫu phiếu** → `/labeler/ocr/templates` (`admin,manager`, quyền sửa chỉ `admin`)
  - **Mô hình OCR** → `/labeler/ocr/models` (chỉ `admin`)
  - **Xuất dữ liệu OCR** → `/labeler/ocr/export` (`admin,manager`)

### 5.1–5.5 Các màn hình đã hoàn thiện
- **Danh sách & Upload (`/labeler/ocr`):** Lọc theo mẫu/trạng thái, tìm kiếm, xóa đơn/hàng loạt, thanh `TIẾN ĐỘ` đếm trường `approved + edited` và tiến độ OCR realtime, chọn sẵn `Loại phiếu` + `Mô hình OCR` + nút `Lưu mặc định` (riêng từng người hoặc mặc định chung cho admin vào `_settings.json`), danh sách hàng đợi gần đây + hủy/xóa job.
- **Đối soát chính (`/labeler/ocr/forms/{form}`):** Chia đôi Split.js (nhớ độ rộng), Konva trái (zoom, pan, xoay 90°, vừa khung, `Ảnh đã căn` / `Ảnh gốc`, `Quét vùng` → `OCR vùng này`), Quill phải (`Trang N` / `Cả phiếu`, lọc `Tất cả / Cần xem / Đã duyệt`, kiểm tra định dạng số/tiền/SĐT sau OCR, bảng 15 dòng cho DS5/DS6 tự tính tổng & liên kết phiếu B3/B4), liên kết 2 chiều theo `bbox_norm`/`words`, thanh chọn màu nổi (Đỏ, Cam, Xanh lá, Tím) + bình luận + bản đồ dấu + phím tắt (`Alt+↓/↑`, `Ctrl+Enter`), so sánh & áp dụng kết quả nhiều mô hình.
- **Quản lý mẫu phiếu (`/labeler/ocr/templates`, `/labeler/ocr/templates/{template}`):** Xem chi tiết theo trang, đồng bộ từ dịch vụ Python, nhập nhanh từ `.docx` (XML thuần), tạo/sửa/xóa mẫu tuỳ biến, gán mô hình mặc định cho từng mẫu và cho `freeform`.
- **Quản lý mô hình (`/labeler/ocr/models`):** Chỉ admin; health check, verify 0 credit, test trên ảnh mẫu, CRUD mô hình, bật/tắt Online, bảng mặc định theo mẫu.
- **Xem trước xuất dữ liệu (`/labeler/ocr/export`):** Thống kê phiếu đủ điều kiện, giao diện chọn phạm vi/định dạng/Kho tri thức, xem trước có che PII.

### 5.6–5.9 Các chức năng Phase 2–5
- **Phase 2:** Cộng tác nhiều người real-time Yjs/WebSocket.
- **Phase 3:** Giao diện xem lịch sử dòng thời gian & khôi phục phiên bản cũ (hiện DB `label_ocr_field_events` đã ghi đầy đủ mọi thao tác `ocr`/`edit`/`review`).
- **Phase 4:** Endpoint xuất file `.docx`, `.xlsx`, `.md`, `.json`, dataset training `.zip` và đẩy trực tiếp vào `/labeler/knowledge` (bỏ qua mọi trường `pii: true` và không xuất DS5/DS6 vào tri thức chatbot).
- **Phase 5:** Trình kéo thả vẽ `bbox` trực quan trên ảnh mẫu trắng, nhập từ Markdown.

---

## 6. Dữ liệu, Phân quyền & An toàn bảo mật

### 6.1 Cơ sở dữ liệu (`database/migrations/2026_11_23_000001_create_label_ocr_tables.php`)
Migration hoàn toàn cộng thêm (**additive-only**, không `ALTER`/`DROP` bất kỳ bảng hệ thống nào đang chạy), tạo **16 bảng mới**:
`label_ocr_templates`, `label_ocr_batches`, `label_ocr_models`, `label_ocr_model_defaults`, `label_ocr_forms`, `label_ocr_pages`, `label_ocr_fields`, `label_ocr_field_events`, `label_ocr_marks`, `label_ocr_comments`, `label_ocr_snapshots`, `label_ocr_jobs`, `label_ocr_results`, `label_ocr_usage`, `label_ocr_pii_viewers`, `label_ocr_ydoc_updates`.

### 6.2 Các lớp kiểm soát bảo mật đã áp dụng & kiểm chứng
- **Auth & RBAC:** Tất cả route `/labeler/ocr*` qua `auth` + `role:admin,manager`; write route `/templates*` và toàn bộ `/models*` qua `role:admin`.
- **Chống IDOR & lộ PII:**
  - `OcrPermissionService::isRosterTemplate()` kiểm tra cả tiền tố `ds` lẫn bản ghi DB `kind = 'roster'` (bảo vệ cả mẫu danh sách tuỳ biến mã khác `ds*`).
  - `OcrFormController::destroyJob()` kiểm tra `canAccessForm()` trước khi xóa job; `index()` và `progress()` lọc bỏ job thuộc phiếu roster khỏi giao diện và JSON khi user thiếu quyền PII.
  - `OcrMarkController` áp dụng `authorizeMark()` kiểm tra cả roster và field PII cho bình luận, resolve và xóa mark.
  - `OcrWorkspaceController::data()` ẩn `pages.*.meta.markdown` và che giá trị/words trường PII khi `! $canViewPii`; `OcrExportController::index()` che PII trong bản xem trước.
  - `OcrPageImageController` kiểm tra path containment (`isSafeDiskPath()`) và thực thi GD mask vùng PII theo nguyên tắc **fail-closed** (trả `503` nếu trang có PII nhưng GD lỗi/không giải mã được ảnh).
- **Chống SSRF & bảo vệ API Key:**
  - 2 lớp ở cả Laravel (`OcrModelService::validateEndpoint()`) và Python (`_validate_outbound_url()`, `_SafeRedirectHandler`): chỉ chấp nhận `http`/`https`, cấm `user:pass@`, chặn IP obfuscated (decimal/hex/octal), chặn metadata hostname & dải `0.0.0.0/8`, `169.254.0.0/16`, `::`, `::ffff:169.254.0.0/112`, `fe80::/10`, `fd00:ec2::254`, gỡ `Authorization` khi redirect sang host khác.
  - Chặn giữ `secret` cũ khi đổi host `endpoint` trong `update()` / `verify()`; chỉ dùng biến môi trường `LLAMA_CLOUD_API_KEY` cho các host LlamaCloud chính thức (`api.cloud.llamaindex.ai`, `api.cloud.eu.llamaindex.ai`).
- **Chống Zip-bomb / XXE / DoS:**
  - Parser `.docx` giới hạn file ≤ 20 MB, ≤ 2.000 entries, `word/document.xml` ≤ 20 MB khi giải nén thực tế, từ chối `<!DOCTYPE` và `<!ENTITY`.
  - Dịch vụ Python kiểm tra `Content-Length` hợp lệ và giới hạn body `MAX_BODY_BYTES` (45 MB, trả `413`).
- **Chống XSS:** Bọc `escapeHtml`/`escapeAttr` trong `workspace.js`, dùng DOM API trong `upload.js`, thay `addslashes()` trong inline `onsubmit` bằng `data-confirm`, và `@json(...)` của Laravel 10 dùng cờ hex escaping (`JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT`).

---

## 7. Route Laravel thực tế (`routes/labeler_ocr.php`)

**Nhóm `auth` + `role:admin,manager` (prefix `/labeler/ocr`, name `labeler.ocr.`):**
- `GET /` (`index`) · `POST /upload` (`upload`) · `GET /progress` (`progress`) · `POST /upload-defaults` (`upload_defaults`)
- `GET /forms/{form}` (`forms.show`) · `GET /forms/{form}/data` (`forms.data`) · `POST /forms/{form}/retry` (`forms.retry`) · `DELETE /forms/{form}` (`forms.destroy`) · `POST /forms/bulk-delete` (`forms.bulk_destroy`) · `DELETE /jobs/{job}` (`jobs.destroy`)
- `GET /forms/{form}/pages/{pageNo}/image` (`forms.pages.image`)
- `POST /forms/{form}/fields/{field}` (`forms.fields.save`) · `POST /forms/{form}/pages/{pageNo}/approve` (`forms.pages.approve`) · `POST /forms/{form}/pages/{pageNo}/assign` (`forms.pages.assign`) · `POST /forms/{form}/reorder-pages` (`forms.reorder_pages`) · `POST /forms/{form}/reocr` (`forms.reocr`) · `POST /forms/{form}/fields/{field}/apply-result/{result}` (`forms.fields.apply_result`)
- `POST /marks` (`marks.store`) · `PATCH /marks/{mark}/resolve` (`marks.resolve`) · `DELETE /marks/{mark}` (`marks.destroy`) · `POST /marks/{mark}/comments` (`marks.comments.store`)
- `GET /templates` (`templates.index`) · `GET /templates/{template}` (`templates.show`) · `GET /export` (`export.index`)

**Nhóm bổ sung `role:admin`:**
- `POST /templates/sync` (`templates.sync`) · `POST /templates/parse-docx` (`templates.parse_docx`) · `POST /templates/freeform-default` (`templates.freeform_default`) · `POST /templates` (`templates.store`) · `PUT /templates/{template}` (`templates.update`) · `DELETE /templates/{template}` (`templates.destroy`)
- `GET /models` (`models.index`) · `GET /models/health` (`models.health`) · `POST /models/verify` (`models.verify`) · `POST /models/toggle-online` (`models.toggle_online`) · `POST /models/defaults` (`models.defaults`) · `POST /models` (`models.store`) · `PUT /models/{model}` (`models.update`) · `DELETE /models/{model}` (`models.destroy`) · `POST /models/{model}/test` (`models.test`)

**Các route bổ sung:** `GET /forms/{form}/history`, `POST /forms/{form}/restore`, `POST /export/generate` (bao gồm nạp kho), `GET /collab-token/{form}`, `/internal/*`, `PUT /templates/{template}/pages/{page}/boxes`, `POST /templates/{template}/import-markdown`.

---

## 8. Trạng thái giai đoạn & tiêu chí kiểm thử

- ✅ **Phase 0 – Khung tích hợp & 6 mẫu phiếu:** Hoàn thành (`OcrPhase0IntegrationTest` xanh).
- ✅ **Phase 1 – Pipeline + đối soát 1 người + tiến độ realtime + quét vùng + mẫu tuỳ biến + freeform:** Hoàn thành (`OcrPhase1IntegrationTest` xanh).
- ✅ **Phase 1B – 3 provider OCR chuẩn (Local OpenAI, OpenAI-compatible/Gemini, LlamaParse cache 0 credit) + verify/test/so sánh:** Hoàn thành (`OcrPhase1BModelsTest` xanh).
- ✅ **Security Hardening – Rà soát & kiểm thử hồi quy bảo mật:** Hoàn thành (**`30/30` PHPUnit test, `404` assertions** trên DB cô lập `iotbacninh_testing` qua `/home/iast/Documents/iotbacninh-docker-test/run-phase1-tests.sh` + `py_compile` + unit test SSRF/zip-bomb/DOCTYPE phía Python).
- **Phase 2 / 3 / 4 / 5 đã có nhánh triển khai và test hồi quy:** Real-time Yjs, UI lịch sử/khôi phục, API xuất file & đẩy RAG Knowledge Base, trình vẽ `bbox` trên ảnh mẫu.

---

## 9. Quy tắc vận hành & bảo vệ DB Production

> [!CAUTION]
> **Tuyệt đối KHÔNG chạy `php artisan test` hay `php artisan migrate:fresh` trên server production** (vì `RefreshDatabase` có thể xóa sạch DB khai báo trong `.env`). Test PHPUnit chỉ chạy qua `./vendor/bin/phpunit` trên DB test cô lập `iotbacninh_testing`.

1. **Trước khi deploy:** `mysqldump` backup DB thật.
2. **Biến môi trường production:** đặt `OCR_SERVICE_TOKEN` ngẫu nhiên mạnh (trùng giữa Laravel `.env` và dịch vụ Python), `DB_QUEUE_RETRY_AFTER=360`, `OCR_QUEUE_CONNECTION=database`, `OCR_QUEUE_NAME=ocr`, `OCR_BIND_HOST=127.0.0.1` cho Python service.
3. **Khởi tạo DB & Worker:**
   - `php artisan migrate --force` (chỉ thêm 16 bảng `label_ocr_*`).
   - `php artisan db:seed --class=OcrModelSeeder --force` (tạo 3 mô hình chuẩn, không đụng bảng khác).
   - `php artisan ocr:sync-templates` (khi Python OCR service đã chạy).
   - Worker riêng: `php artisan queue:work database --queue=ocr --sleep=3 --tries=3 --timeout=300 --memory=512`.
