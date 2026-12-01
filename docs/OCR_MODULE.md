# Phân hệ Số hoá phiếu (OCR) — `/labeler/ocr`

## 1. Kiến trúc tách 2 repository

Phân hệ OCR gồm **2 thành phần độc lập** (bắt buộc chạy song song trên server):

```text
Trình duyệt ──► Laravel Web (/var/www/smartagriculture.kennatech.vn)
                     │ ghi job vào bảng `iotbacninh.jobs` (queue = ocr)
                     ▼
           iotbacninh-ocr-worker (PHP systemd chạy nền trên host)
                     │ gửi ảnh + nhận kết quả qua HTTP nội bộ (X-OCR-Token)
                     ▼
           iotbacninh-ocr-service (Docker Python ở 127.0.0.1:9060)
```

1. **Laravel (`iotbacninh`, nhánh `main`)**:
   - Sở hữu toàn bộ giao diện Blade (`resources/views/labeling/ocr/*`), phân quyền (`auth`, `role:admin,manager`, `label_ocr_pii_viewers`), 16 bảng `label_ocr_*`, lưu trữ ảnh riêng tư trên disk `ocr` (`storage/app/ocr`), hàng đợi (`database`, queue `ocr`), lịch sử chỉnh sửa, xuất dữ liệu và nạp vào RAG Knowledge Base.
   - Giao tiếp tới dịch vụ Python duy nhất qua `App\Services\Ocr\OcrServiceClient` (header `X-OCR-Token`).
2. **Python `iotbacninh-ocr-service`** (`https://gitlab.vienkhcnud.vn/ai_team/iotbacninh-ocr-service.git`):
   - Chạy HTTP server nội bộ tại `127.0.0.1:9060`, xác thực header `X-OCR-Token`.
   - Quản lý 6 mẫu phiếu gốc (`b1`, `b2`, `b3`, `b4`, `ds5_b3`, `ds6_b4`), xử lý tiền xử lý/căn chỉnh/trừ mẫu/nhận dạng ô tick, gọi provider OCR (local & online), sinh file `.docx`/`.xlsx`/`.zip` và (tuỳ chọn) chạy WebSocket cộng tác `ocr_collab.py` (`127.0.0.1:9061`).
   - Không truy cập trực tiếp các bảng nghiệp vụ MariaDB/MySQL của Laravel.

---

## 2. Yêu cầu môi trường & Cài đặt Laravel (Production VPS)

### Yêu cầu PHP
- PHP >= 8.1 kèm các extension: `ext-intl` (chuẩn hóa Unicode NFC tiếng Việt qua `Normalizer::FORM_C`), `ext-gd` (che vùng PII trên ảnh quét), `ext-zip` (xuất `.docx`/`.xlsx`/`.zip`), `ext-mbstring`, `ext-pdo_mysql`, `ext-openssl`, `ext-fileinfo`.

### Cấu hình biến môi trường (`.env`)
Giữ nguyên `QUEUE_CONNECTION=sync` của hệ thống cũ; chỉ bổ sung khối `OCR_*` sau vào cuối `.env`:
```env
DB_QUEUE_RETRY_AFTER=360
OCR_SERVICE_BASE_URL=http://127.0.0.1:9060
OCR_SERVICE_TOKEN=<chuoi-bi-mat-chung-giua-laravel-va-python>
OCR_SERVICE_TIMEOUT=180
OCR_SERVICE_CONNECT_TIMEOUT=10
OCR_QUEUE_CONNECTION=database
OCR_QUEUE_NAME=ocr
OCR_ALLOW_ONLINE_MODELS=true
OCR_BLOCK_PII_ONLINE=true
OCR_CROSS_REVIEW=false
OCR_COLLAB_URL=
OCR_LOW_CONF_THRESHOLD=0.8
```
> **Quan trọng:** Mỗi khi thay đổi `.env` trên production, **bắt buộc** chạy lại `sudo -u www-data php artisan optimize && sudo systemctl restart iotbacninh-ocr-worker` để config cache và worker nhận giá trị mới.

### Quy trình chạy lần đầu trên VPS (`/var/www/smartagriculture.kennatech.vn`)
```bash
cd /var/www/smartagriculture.kennatech.vn

# 1. Tạo thư mục lưu ảnh phiếu riêng tư ngoài public/ và cấp quyền www-data
sudo mkdir -p storage/app/ocr
sudo chown -R www-data:www-data storage/app/ocr
sudo chmod 750 storage/app/ocr

# 2. Chạy migration tạo 16 bảng label_ocr_* (deploy.yml đã chạy sẵn khi merge main)
sudo -u www-data php artisan migrate --force

# 3. Khởi tạo cấu hình 3 mô hình OCR chuẩn (chỉ ghi bảng mới label_ocr_models)
sudo -u www-data php artisan db:seed --class=OcrModelSeeder --force

# 4. Sau khi dịch vụ Python OCR đã chạy tại 127.0.0.1:9060, đồng bộ 6 mẫu phiếu
sudo -u www-data php artisan ocr:sync-templates
```

---

## 3. Vận hành trên VPS (Queue Worker, Docker Python Service, Nginx & Xem Log)

### A. Systemd cho Laravel OCR Queue Worker (Bắt buộc — kể cả khi Python chạy bằng Docker)
Web Laravel chạy bằng PHP trên host, không nằm trong Docker; worker này lấy job từ bảng `jobs` (`queue = ocr`), gửi sang Docker Python (`127.0.0.1:9060`) và lưu kết quả về DB.

```bash
sudo tee /etc/systemd/system/iotbacninh-ocr-worker.service >/dev/null <<'EOF'
[Unit]
Description=IoT Bac Ninh OCR Queue Worker
After=network.target mariadb.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/smartagriculture.kennatech.vn
ExecStart=/usr/bin/php -d memory_limit=512M /var/www/smartagriculture.kennatech.vn/artisan queue:work database --queue=ocr --tries=2 --timeout=300 --sleep=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

sudo systemctl daemon-reload
sudo systemctl enable --now iotbacninh-ocr-worker
sudo systemctl status iotbacninh-ocr-worker --no-pager
```

### B. Khởi chạy dịch vụ Python OCR bằng Docker Compose (repo riêng)
```bash
git clone https://gitlab.vienkhcnud.vn/ai_team/iotbacninh-ocr-service.git /home/bacninhchatbot/iotbacninh-ocr-service
cd /home/bacninhchatbot/iotbacninh-ocr-service
cp -n .env.example .env
# Điền OCR_SERVICE_TOKEN trùng KHỚP với .env của Laravel
nano .env
mkdir -p ocr-cache
sudo docker compose up -d --build

# Kiểm tra health (bắt buộc gửi header X-OCR-Token)
TOKEN=$(grep '^OCR_SERVICE_TOKEN=' .env | cut -d= -f2-)
curl -s -H "X-OCR-Token: ${TOKEN}" http://127.0.0.1:9060/v1/health; echo ""
```

### C. Xem log & xử lý sự cố nhanh
```bash
# 1. Log Laravel OCR Queue Worker
sudo systemctl status iotbacninh-ocr-worker --no-pager
sudo journalctl -u iotbacninh-ocr-worker -n 100 -f

# 2. Log container Python OCR (Docker)
cd /home/bacninhchatbot/iotbacninh-ocr-service
sudo docker compose ps
sudo docker compose logs -f --tail=100 ocr-service

# 3. Log ứng dụng Laravel
tail -n 100 -f /var/www/smartagriculture.kennatech.vn/storage/logs/laravel.log

# 4. Kiểm tra job kẹt / lỗi trong MariaDB
sudo mariadb -e "
  SELECT COUNT(*) AS pending_queue_jobs FROM iotbacninh.jobs WHERE queue = 'ocr';
  SELECT id, model_id, status, progress, LEFT(error, 300) AS error, updated_at
    FROM iotbacninh.label_ocr_jobs ORDER BY id DESC LIMIT 10;
  SELECT id, queue, LEFT(exception, 300) AS exception, failed_at
    FROM iotbacninh.failed_jobs ORDER BY id DESC LIMIT 5;
"
```

### D. Đoạn cấu hình Nginx (khi bật WebSocket cộng tác `OCR_COLLAB_URL`)
```nginx
location /labeler/ocr/ws/ {
    proxy_pass http://127.0.0.1:9061/ws/;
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
| `POST /v1/export/xlsx` | JSON `{ "forms_by_template": { "b1": [{ "fields": [...], "marks": [...] }] } }` | Binary `.xlsx` |
| `POST /v1/export/training` | JSON `{ "pages": [{ "image": "<base64>", "items": [{ "id", "value", "bbox_norm" }] }] }` | Binary `.zip` (crop + `labels.jsonl`) |

### Endpoints nội bộ phía Laravel (Phase 2 — chỉ chấp nhận `127.0.0.1` + token dịch vụ, miễn CSRF)
- `GET /labeler/ocr/internal/forms/{form}/state?user_id={user}&field_id={field}` — kiểm tra quyền và trả trạng thái của trường để khởi tạo Y.Doc.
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

---

## 6. Quy ước `field_key` và schema mẫu

Mọi mẫu phiếu (`b1`, `b2`, `b3`, `b4`, `ds5_b3`, `ds6_b4`) được trích trực tiếp từ tệp `.docx` nguồn sang ảnh tham chiếu **200 DPI** (`≈1654×2339 px`) kèm toàn bộ tọa độ `bbox: [x, y, w, h]` tính theo pixel của ảnh ở 200 DPI.

- **Nguồn render (`render_source`)**:
  - `word_pdf`: khi có sẵn file `.pdf` xuất từ Microsoft Word cạnh file `.docx` (giữ nguyên ngắt trang và vị trí bản in thật).
  - `libreoffice`: dự phòng khi chỉ có `.docx` (lưu ý một số mẫu dài như `b2` có thể ngắt trang khác Word, ví dụ 8 trang thay vì 7 trang).
- **Thông tin chung đầu trang 1**: `ma_phieu` (`form_code`), `ngay_dieu_tra` (`date`), `dia_diem` (`text_line`), `nguoi_dieu_tra` (`text_line`). Chữ ký cuối phiếu: `ky_nguoi_tra_loi`, `ky_nguoi_dieu_tra` (`signature`, `pii: true`).
- **Câu hỏi phần thân (tiền tố `cNN`, 2 chữ số)**:
  - Câu trả lời mở nhiều dòng: `cNN.tra_loi` (nếu tràn trang sau thêm `cNN.tra_loi_2`), gắn `verbatim: true` nếu là câu *"ghi nguyên văn"* hoặc *"Tình huống"*.
  - Mục con có gạch đầu dòng / nhãn phụ: `cNN.<nhãn_slug>` (tối đa 4 từ không dấu, phân loại `number`, `percent`, `money`, `phone`, `text_line` hoặc `text_block`).
  - Nhóm ô chọn: `cNN.chon` (`cNN.chon_2` nếu có nhiều nhóm); nếu có phương án `☐ Khác: …` thì dùng kiểu `checkbox_other` kèm `other_field: "cNN.khac"` và trường `text_line` `cNN.khac`.
  - Bảng dữ liệu (`table`, kể cả bảng tách trang có lặp lại tiêu đề): trả về mỗi ô dưới dạng `cNN.<dòng>.<cột>`. `OcrFormStatusService::resolveFieldView()` tự động ánh xạ về `text_line` với tọa độ `bbox` và `page` riêng của ô đó.
  - Ma trận lựa chọn (`checkbox_matrix`): mỗi dòng trả về `cNN.<dòng>`, `resolveFieldView()` ánh xạ về `checkbox_group` một lựa chọn theo các cột của ma trận.
- **Danh sách ký nhận (`ds5_b3`, `ds6_b4`, `kind: roster`)**:
  - Từng dòng 1–15: `row_NN.ho_ten`, `row_NN.chuc_vu_don_vi`, `row_NN.so_dien_thoai`, `row_NN.ky_nhan` (toàn bộ `pii: true`).
  - Phần tổng kết & ký: `tong_cong`, `tong_so_nguoi`, `tong_so_tien`, `tong_so_tien_bang_chu`, `dia_danh`, `ngay_lap`, `ky_nguoi_lap`, `ky_chu_nhiem`, `ky_thu_truong`.

Repo dịch vụ Python `ocr_service` thực tế cần dùng cùng thuật toán trích mẫu và quy ước `field_key` như bộ sinh mẫu `build-templates.py` để khớp hoàn toàn với schema giao diện Laravel.

## Vận hành phase 2–5

Xem kế hoạch, thứ tự nhánh và tiêu chí nghiệm thu trong [OCR_PHASE_PLAN.md](OCR_PHASE_PLAN.md).

- **Cộng tác.** Máy chủ HTTP OCR dùng cổng 9060. Tiến trình riêng `python ocr_collab.py` nghe loopback cổng 9061. Đặt `OCR_SERVICE_TOKEN` giống bên Laravel và `OCR_INTERNAL_URL` tới HTTP Laravel trên loopback, kết thúc bằng `/labeler/ocr/internal`. Docker dùng chung network namespace của app để callback thật sự đến từ loopback. Trên HTTPS, đặt `OCR_COLLAB_URL=/labeler/ocr/ws/` và dùng đoạn proxy ở trên. Mỗi tab lấy token mới sau khi kết nối lại. Các chỉnh sửa chưa gửi được giữ trong tab đang mở.
- **Lịch sử.** Mở **Lịch sử** từ phiếu. Đặt `OCR_CROSS_REVIEW=true` để yêu cầu người khác duyệt trường vừa sửa. Khi khôi phục, trường quay lại trạng thái đã sửa.
- **Xuất.** Chọn phiếu hoặc đợt và định dạng tại `/labeler/ocr/export`. Bản chụp được tạo khi xuất thành công. Training cần ảnh quét và tọa độ đủ để ghép ảnh với nhãn. Kho tri thức dùng các câu trả lời B1–B4 đã lọc thông tin cá nhân. Word sử dụng file gốc nếu thư mục mẫu có `source/*.docx`; mẫu tùy biến thiếu file gốc dùng bố cục văn bản.
- **Mẫu.** Trong trang chi tiết, admin chọn trường và kéo khung hoặc thay ảnh mẫu trắng PNG. Lưu khung tạo phiên bản mới. Markdown xuất từ hệ thống mang mã trường trong comment `ocr-field` và giá trị ở dòng trích dẫn. Chọn đúng phiên bản mẫu khi nhập lại. Các trường chưa có giá trị nhập chờ đối soát.
