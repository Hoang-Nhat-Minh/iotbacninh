# Phân hệ Số hoá phiếu (OCR) — `/labeler/ocr`

## 1. Kiến trúc tách 2 repository

Phân hệ OCR được chia thành 2 thành phần độc lập giao tiếp qua HTTP nội bộ (`127.0.0.1`):

1. **Laravel (`iotbacninh`, nhánh `feature/ocr`)**:
   - Sở hữu toàn bộ giao diện Blade (`resources/views/labeling/ocr/*`), phân quyền (`auth`, `role:admin,manager`, `label_ocr_pii_viewers`), bảng cơ sở dữ liệu MySQL (`label_ocr_*`), lưu trữ ảnh riêng tư trên disk `ocr` (`storage/app/ocr`), hàng đợi (`database`, queue `ocr`), lịch sử chỉnh sửa, xuất dữ liệu và nạp vào RAG Knowledge Base.
   - Giao tiếp tới dịch vụ Python duy nhất qua `App\Services\Ocr\OcrServiceClient` (header `X-OCR-Token`).
2. **Python `ocr_service` (repo riêng độc lập)**:
   - Chạy FastAPI tại `127.0.0.1:9060`, xác thực header `X-OCR-Token`.
   - Quản lý 6 mẫu phiếu gốc (`b1`, `b2`, `b3`, `b4`, `ds5_b3`, `ds6_b4`), xử lý tiền xử lý/căn chỉnh/trừ mẫu/nhận dạng ô tick, gọi provider OCR (local & online), sinh file `.docx`/`.xlsx`/`.zip` và (Phase 2) chạy WebSocket Yjs `pycrdt-websocket`.
   - Không truy cập trực tiếp các bảng nghiệp vụ MySQL của Laravel (ngoại lệ duy nhất ở Phase 2 là ghi `label_ocr_ydoc_updates`).

---

## 2. Yêu cầu môi trường & Cài đặt Laravel (Local / VPS)

### Yêu cầu PHP
- PHP >= 8.1 kèm các extension: `ext-intl` (bắt buộc để chuẩn hóa Unicode NFC tiếng Việt qua `Normalizer::FORM_C`), `ext-mbstring`, `ext-pdo_mysql`, `ext-openssl`, `ext-fileinfo`.

### Cấu hình biến môi trường (`.env`)
```env
OCR_SERVICE_BASE_URL=http://127.0.0.1:9060
OCR_SERVICE_TOKEN=<chuoi-bi-mat-chung-giua-laravel-va-python>
OCR_SERVICE_TIMEOUT=60
OCR_SERVICE_CONNECT_TIMEOUT=5
OCR_QUEUE_CONNECTION=database
OCR_QUEUE_NAME=ocr
OCR_ALLOW_ONLINE_MODELS=false
OCR_LOW_CONF_THRESHOLD=0.8
```

### Quy trình chạy lần đầu
```bash
# 1. Tạo các thư mục storage cần thiết và cấp quyền thư mục lưu ảnh phiếu riêng tư
mkdir -p storage/framework/views storage/framework/cache/data storage/framework/sessions storage/app/ocr bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# 2. Chạy migration tạo 16 bảng label_ocr_*
php artisan migrate --force

# 3. Khởi tạo cấu hình mô hình OCR mặc định (mock đang bật, các provider khác đang tắt)
php artisan db:seed --class=OcrModelSeeder

# 4. Đồng bộ danh sách mẫu phiếu từ dịch vụ Python ocr_service
php artisan ocr:sync-templates
```

---

## 3. Cấu hình vận hành trên VPS (Queue Worker, Python Service & Nginx)

### A. Systemd cho Laravel OCR Queue Worker
`QUEUE_CONNECTION` chung của hệ thống giữ nguyên `sync`; chỉ các job OCR sử dụng connection `database` với queue tên `ocr`.

Tạo `/etc/systemd/system/iotbacninh-ocr-worker.service`:
```ini
[Unit]
Description=IoT Bac Ninh Laravel OCR Queue Worker
After=network.target mysql.service

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/smartagriculture.kennatech.vn
ExecStart=/usr/bin/php artisan queue:work database --queue=ocr --sleep=3 --tries=3 --timeout=60 --max-time=3600

[Install]
WantedBy=multi-user.target
```

### B. Systemd cho dịch vụ Python `ocr_service` (repo riêng)
```ini
[Unit]
Description=IoT Bac Ninh Python OCR Service
After=network.target

[Service]
User=www-data
Group=www-data
WorkingDirectory=/opt/ocr_service
Environment="OCR_SERVICE_TOKEN=<cung-token-voi-laravel>"
ExecStart=/opt/ocr_service/.venv/bin/uvicorn app.main:app --host 127.0.0.1 --port 9060
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

### C. Đoạn cấu hình Nginx (bao gồm proxy WebSocket Phase 2)
```nginx
location /labeler/ocr/ws/ {
    proxy_pass http://127.0.0.1:9060/ws/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_read_timeout 3600s;
}
```

---

## 4. Hợp đồng giao tiếp HTTP giữa Laravel và repo Python `ocr_service`

Mọi request từ Laravel gửi tới `ocr_service` đều đính kèm header:
- `X-OCR-Token: <OCR_SERVICE_TOKEN>`

### Endpoints phía Python `ocr_service` (`127.0.0.1:9060`)

| Method & Path | Đầu vào | Đầu ra chuẩn |
|---|---|---|
| `GET /v1/health` | — | `200 JSON`: `{"ok": true, "status": "ok", "version": "1.0"}` |
| `GET /v1/templates` | — | `200 JSON`: `{"templates": [ { "template_id", "version", "kind", "title", "audience", "pages", "code_prefix", "footer_pattern", "dpi", "sections", "fields", "rows" } ]}` |
| `GET /v1/templates/{id}/pages/{n}.png` | Path params `id`, `n` | `200 image/png` |
| `POST /v1/process` | `multipart/form-data`: `file` (PNG/JPG/PDF), `template_hint` (tuỳ chọn), `model_config` (JSON, tuỳ chọn) | `200 JSON`: `{"pages": [{"template_id", "template_version", "page_no", "confidence", "needs_assignment", "align_score", "aligned_png_b64", "form_code_guess", "fields": [{"field_key", "page_no", "type", "ocr_text", "ocr_conf", "words", "ink_ratios", "align_score", "error"}]}]}` |
| `POST /v1/ocr` | JSON hoặc multipart (`image`, `bboxes`, `model_config`, `hints`) | `200 JSON`: `{"results": [{"field_key", "text", "conf", "words": [{"text", "bbox", "conf"}], "latency_ms"}]}` |
| `POST /v1/models/test` | `multipart/form-data`: `file` (ảnh crop), `model_config` (JSON) | `200 JSON`: `{"text": "...", "conf": 0.92, "words": [...], "latency_ms": 145}` |
| `POST /v1/export/docx` | JSON `{ "template_id", "forms": [...] }` | Binary `.docx` |
| `POST /v1/export/xlsx` | JSON `{ "forms_by_template": {...}, "marks": [...] }` | Binary `.xlsx` |
| `POST /v1/export/training` | JSON `{ "items": [...] }` | Binary `.zip` (crop + `labels.jsonl`) |

### Endpoints nội bộ phía Laravel (Phase 2 — chỉ chấp nhận `127.0.0.1` + token dịch vụ, miễn CSRF)
- `GET /labeler/ocr/internal/forms/{form}/state` — trả trạng thái hiện tại của các trường để khởi tạo Y.Doc.
- `POST /labeler/ocr/internal/field-events` — nhận sự kiện thay đổi đã gom theo người/trường để Laravel lưu giá trị và ghi `label_ocr_field_events`.

---

## 5. Quy trình thêm mẫu phiếu mới (không cần sửa code PHP)

1. Khai báo mẫu mới (`template.yaml`, ảnh trang 200 DPI, `template.md.j2`) trong repo Python `ocr_service`.
2. Đảm bảo endpoint `GET /v1/templates` của `ocr_service` trả về thông tin mẫu mới (hoặc tăng `version` nếu cập nhật mẫu cũ).
3. Trong Laravel, chạy:
   ```bash
   php artisan ocr:sync-templates
   ```
   (hoặc bấm nút **Đồng bộ mẫu từ dịch vụ OCR** tại `/labeler/ocr/templates` bằng tài khoản admin). Các phiếu cũ giữ nguyên `template_version` đã xử lý; phiếu mới dùng phiên bản mới nhất.
