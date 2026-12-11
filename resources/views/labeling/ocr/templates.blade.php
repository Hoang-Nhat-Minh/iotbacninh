@extends('layouts.labeler')

@section('title', 'Mẫu Phiếu OCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    @php
        $templatesPayload = [];
        foreach ($templates as $tItem) {
            $tSchema = is_array($tItem->schema) ? $tItem->schema : [];
            $templatesPayload[$tItem->id] = [
                'id' => $tItem->id,
                'template_id' => $tItem->template_id,
                'version' => $tItem->version,
                'kind' => $tItem->kind,
                'title' => $tItem->title,
                'audience' => $tItem->audience ?? '',
                'pages' => (int) $tItem->pages,
                'default_model_id' => $defaultsByTemplate[$tItem->template_id] ?? null,
                'fields' => is_array($tSchema['fields'] ?? null) ? $tSchema['fields'] : [],
            ];
        }
    @endphp
    <div class="ocr-page"
        id="ocr-templates-page"
        data-store-url="{{ route('labeler.ocr.templates.store') }}"
        data-update-template="{{ route('labeler.ocr.templates.update', ['template' => '__ID__']) }}"
        data-parse-docx-url="{{ route('labeler.ocr.templates.parse_docx') }}"
        data-csrf="{{ csrf_token() }}">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-layout-text-window-reverse text-primary me-2"></i>
                    Cấu Hình Loại Phiếu &amp; Câu Hỏi OCR
                </h4>
                <p class="page-subtitle">
                    Tự tạo loại phiếu mới (nhập nhanh từ file <code>.docx</code>, <code>.md</code> hoặc chạy OCR từ <code>.pdf</code>, hoặc thêm câu hỏi thủ công), chỉnh sửa danh sách trường và gán mô hình OCR mặc định cho từng loại phiếu.
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }}">
                    <span class="ocr-dot"></span>
                    {{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}
                </span>

                @if ($canSync)
                    <button type="button" class="btn btn-outline-primary" id="ocr-btn-import-docx-tpl">
                        <i class="bi bi-file-earmark-arrow-up"></i>
                        <span>Nhập từ file (.docx / .md / .pdf)</span>
                    </button>

                    <button type="button" class="btn btn-primary-gradient px-3" id="ocr-btn-create-tpl">
                        <i class="bi bi-plus-lg"></i>
                        <span>Tạo loại phiếu mới</span>
                    </button>

                    <form action="{{ route('labeler.ocr.templates.sync') }}" method="POST" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary" title="Đồng bộ các mẫu hệ thống từ dịch vụ OCR Python">
                            <i class="bi bi-arrow-repeat"></i>
                            <span>Đồng bộ mẫu hệ thống</span>
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        @if ($canSync)
            <div class="ocr-shell p-3 mb-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="ocr-badge ocr-badge-pending mono">FREEFORM</span>
                    <div>
                        <div class="fw-semibold">OCR Tự Do (tự tạo biểu mẫu khi OCR)</div>
                        <div class="small text-muted">Tự động nhận diện tiêu đề, câu hỏi, trường thông tin, ô tick và bảng biểu để dựng biểu mẫu đối soát ngay khi OCR (không cần khai báo mẫu trước).</div>
                    </div>
                </div>
                <form action="{{ route('labeler.ocr.templates.freeform_default') }}" method="POST" class="d-flex align-items-center gap-2 m-0">
                    @csrf
                    <label class="small text-muted text-nowrap mb-0" for="ocr-freeform-model-select">Mô hình mặc định:</label>
                    <select id="ocr-freeform-model-select" name="model_id" class="form-select form-select-sm" style="min-width: 240px;">
                        <option value="">-- Tự chọn mô hình đang bật --</option>
                        @foreach ($allModels as $m)
                            <option value="{{ $m->id }}" {{ (int) ($freeformDefaultModelId ?? 0) === (int) $m->id ? 'selected' : '' }}>
                                [{{ $m->kind === 'online' ? 'Online' : 'Local' }}] {{ $m->name }}{{ $m->enabled ? '' : ' (Đang tắt)' }}
                            </option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-outline-primary btn-sm text-nowrap">Lưu</button>
                </form>
            </div>
        @endif

        <div class="ocr-shell p-4">
            <div class="table-responsive">
                <table class="ocr-table">
                    <thead>
                        <tr>
                            <th>Mã mẫu</th>
                            <th>Tên mẫu phiếu &amp; Đối tượng</th>
                            <th>Loại</th>
                            <th class="text-center">Trang · Trường</th>
                            <th>Mô hình OCR mặc định</th>
                            <th class="text-end">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($templates as $tpl)
                            @php
                                $schemaArr = is_array($tpl->schema) ? $tpl->schema : [];
                                $fieldsCount = is_array($schemaArr['fields'] ?? null)
                                    ? count($schemaArr['fields'])
                                    : (is_array($schemaArr['rows'] ?? null) ? count($schemaArr['rows']) : 0);
                                $isCustom = ! empty($schemaArr['custom']);
                                $isCustomEdited = ! empty($schemaArr['custom_edited']);
                                $defModelId = $defaultsByTemplate[$tpl->template_id] ?? null;
                                $defModel = $defModelId ? $allModels->firstWhere('id', $defModelId) : null;
                            @endphp
                            <tr>
                                <td>
                                    <span class="mono fw-bold text-primary">{{ $tpl->template_id }}</span>
                                    <div class="small text-muted mono">v{{ $tpl->version }}</div>
                                </td>
                                <td>
                                    <div class="fw-semibold">{{ $tpl->title }}</div>
                                    <div class="small text-muted">
                                        {{ $tpl->audience ?: 'Chưa ghi đối tượng' }}
                                        @if ($isCustom)
                                            · <span class="text-primary fw-semibold">Tự tạo</span>
                                        @elseif ($isCustomEdited)
                                            · <span class="text-info fw-semibold">Đã tùy chỉnh</span>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <span class="ocr-badge {{ $tpl->kind === 'roster' ? 'ocr-badge-warning' : 'ocr-badge-ready' }}">
                                        {{ __('ocr.template_kinds.' . $tpl->kind, [], 'vi') }}
                                    </span>
                                </td>
                                <td class="text-center">
                                    <span class="fw-semibold">{{ $tpl->pages }}</span> trang · <span class="fw-semibold">{{ $fieldsCount }}</span> trường
                                </td>
                                <td>
                                    @if ($defModel)
                                        <span class="ocr-badge {{ $defModel->kind === 'online' ? 'ocr-badge-online' : 'ocr-badge-local' }}">
                                            {{ $defModel->name }}
                                        </span>
                                    @else
                                        <span class="text-muted small">Mặc định chung / Local</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <a href="{{ route('labeler.ocr.templates.show', $tpl) }}" class="btn btn-outline-secondary btn-sm" title="Xem danh sách trường">
                                            <i class="bi bi-eye"></i>
                                            <span>Xem</span>
                                        </a>
                                        @if ($canSync)
                                            <button type="button" class="btn btn-outline-primary btn-sm ocr-btn-edit-tpl" data-tpl-id="{{ $tpl->id }}">
                                                <i class="bi bi-pencil"></i>
                                                <span>Sửa</span>
                                            </button>
                                            <form action="{{ route('labeler.ocr.templates.destroy', $tpl) }}" method="POST" class="m-0"
                                                data-confirm="Xóa mẫu phiếu {{ $tpl->template_id }} ({{ $tpl->title }})?"
                                                onsubmit="return confirm(this.dataset.confirm);">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-danger btn-sm" title="Xóa mẫu phiếu">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-5 text-muted">
                                    <i class="bi bi-file-earmark-x fs-2 d-block mb-2 opacity-50"></i>
                                    <div class="fw-semibold text-dark mb-1">Chưa có mẫu phiếu nào</div>
                                    <div>Bấm <strong>Tạo loại phiếu mới</strong>, <strong>Nhập từ .docx</strong> hoặc <strong>Đồng bộ mẫu hệ thống</strong>.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @if ($canSync)
        <!-- Modal Tạo / Sửa Loại Phiếu Custom & Gán Mô Hình OCR Mặc Định -->
        <div class="modal fade" id="ocrTemplateFormModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
                <form id="ocr-tpl-form" method="POST" action="{{ route('labeler.ocr.templates.store') }}" class="modal-content">
                    @csrf
                    <input type="hidden" id="ocr-tpl-method" name="_method" value="POST" disabled>
                    <input type="hidden" id="ocr-tpl-fields-json" name="fields_json" value="[]">

                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="ocr-tpl-modal-title">Tạo Loại Phiếu Custom</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                    </div>

                    <div class="modal-body d-flex flex-column gap-3">
                        <div class="p-3 rounded-3 bg-light border d-flex flex-wrap align-items-center justify-content-between gap-2" id="ocr-tpl-docx-box">
                            <div>
                                <div class="fw-semibold small"><i class="bi bi-file-earmark-richtext text-primary me-1"></i>Nhập nhanh cấu trúc câu hỏi từ file (.docx, .md, .pdf)</div>
                                <div class="text-muted" style="font-size: 12px;">Đọc trực tiếp cấu trúc từ <code>.docx</code>, Markdown (<code>.md</code>) hoặc chạy OCR trích xuất câu hỏi, ô tick và bảng từ file <code>.pdf</code> để điền sẵn vào danh sách bên dưới.</div>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <input type="file" id="ocr-tpl-docx-input" accept=".docx,.md,.markdown,.pdf,application/pdf,text/markdown" class="form-control form-control-sm" style="max-width: 270px;">
                                <button type="button" class="btn btn-outline-primary btn-sm text-nowrap" id="ocr-tpl-parse-docx-btn">
                                    <i class="bi bi-magic"></i>
                                    <span>Đọc cấu trúc</span>
                                </button>
                            </div>
                        </div>
                        <div id="ocr-tpl-docx-status" class="d-none"></div>

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label" for="ocr-tpl-id">Mã loại phiếu <span class="text-danger">*</span></label>
                                <input type="text" id="ocr-tpl-id" name="template_id" class="form-control mono" required maxlength="64"
                                    placeholder="vd: b5_lua hoặc ks_custom">
                                <div class="form-text">Chữ thường, số, gạch dưới <code>_</code>.</div>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label" for="ocr-tpl-title">Tên loại phiếu <span class="text-danger">*</span></label>
                                <input type="text" id="ocr-tpl-title" name="title" class="form-control" required maxlength="255"
                                    placeholder="Ví dụ: Phiếu khảo sát cây ăn quả...">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="ocr-tpl-audience">Đối tượng khảo sát</label>
                                <input type="text" id="ocr-tpl-audience" name="audience" class="form-control" maxlength="255"
                                    placeholder="Ví dụ: Hộ nông dân">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="ocr-tpl-kind">Nhóm phiếu <span class="text-danger">*</span></label>
                                <select id="ocr-tpl-kind" name="kind" class="form-select" required>
                                    <option value="questionnaire">Phiếu hỏi</option>
                                    <option value="roster">Danh sách ký nhận</option>
                                    <option value="freeform">OCR tự do</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="ocr-tpl-pages">Số trang <span class="text-danger">*</span></label>
                                <input type="number" id="ocr-tpl-pages" name="pages" class="form-control" min="1" max="50" value="1" required>
                            </div>
                            <div class="col-md-7">
                                <label class="form-label" for="ocr-tpl-default-model">Mô hình OCR mặc định cho loại phiếu này</label>
                                <select id="ocr-tpl-default-model" name="default_model_id" class="form-select">
                                    <option value="">-- Tự chọn mô hình đang bật --</option>
                                    @foreach ($allModels as $m)
                                        <option value="{{ $m->id }}">
                                            [{{ $m->kind === 'online' ? 'Online' : 'Local' }}] {{ $m->name }}{{ $m->enabled ? '' : ' (Đang tắt)' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                            <div>
                                <h6 class="fw-bold mb-0">Danh Sách Câu Hỏi / Trường Dữ Liệu</h6>
                                <div class="small text-muted">Có thể thêm, sửa nhãn, kiểu dữ liệu, các lựa chọn checkbox hoặc xóa bất kỳ trường nào.</div>
                            </div>
                            <button type="button" class="btn btn-outline-success btn-sm" id="ocr-tpl-add-field-btn">
                                <i class="bi bi-plus-circle"></i>
                                <span>Thêm câu hỏi</span>
                            </button>
                        </div>

                        <div class="table-responsive border rounded-3" style="max-height: 360px; overflow-y: auto;">
                            <table class="table table-sm align-middle mb-0" id="ocr-tpl-fields-table">
                                <thead class="table-light sticky-top">
                                    <tr style="font-size: 12px;">
                                        <th style="width: 155px;">Mã trường</th>
                                        <th style="width: 65px;">Trang</th>
                                        <th style="width: 90px;">Câu</th>
                                        <th>Nhãn câu hỏi</th>
                                        <th style="width: 145px;">Kiểu trường</th>
                                        <th style="width: 185px;">Lựa chọn (dấu phẩy)</th>
                                        <th class="text-center" style="width: 65px;" title="Ghi nguyên văn">Ng.văn</th>
                                        <th class="text-center" style="width: 45px;" title="Dữ liệu cá nhân (loại khỏi Kho tri thức RAG)">PII</th>
                                        <th style="width: 95px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="ocr-tpl-fields-tbody"></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Hủy</button>
                        <button type="submit" class="btn btn-primary-gradient px-4" id="ocr-tpl-save-btn">
                            <i class="bi bi-check-lg"></i>
                            <span>Lưu loại phiếu</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    const pageEl = document.getElementById('ocr-templates-page');
                    const modalEl = document.getElementById('ocrTemplateFormModal');
                    if (!pageEl || !modalEl) return;

                    const TEMPLATES_MAP = @json($templatesPayload);
                    const storeUrl = pageEl.dataset.storeUrl;
                    const updateTpl = pageEl.dataset.updateTemplate;
                    const parseDocxUrl = pageEl.dataset.parseDocxUrl;
                    const csrfToken = pageEl.dataset.csrf;

                    const formEl = document.getElementById('ocr-tpl-form');
                    const methodEl = document.getElementById('ocr-tpl-method');
                    const fieldsJsonEl = document.getElementById('ocr-tpl-fields-json');
                    const modalTitleEl = document.getElementById('ocr-tpl-modal-title');
                    const tidEl = document.getElementById('ocr-tpl-id');
                    const titleEl = document.getElementById('ocr-tpl-title');
                    const audienceEl = document.getElementById('ocr-tpl-audience');
                    const kindEl = document.getElementById('ocr-tpl-kind');
                    const pagesEl = document.getElementById('ocr-tpl-pages');
                    const defModelEl = document.getElementById('ocr-tpl-default-model');
                    const tbodyEl = document.getElementById('ocr-tpl-fields-tbody');
                    const docxInput = document.getElementById('ocr-tpl-docx-input');
                    const docxBtn = document.getElementById('ocr-tpl-parse-docx-btn');
                    const docxStatus = document.getElementById('ocr-tpl-docx-status');

                    const FIELD_TYPES = [
                        ['text_line', 'Dòng ngắn'],
                        ['text_block', 'Đoạn văn dài'],
                        ['number', 'Số'],
                        ['percent', 'Phần trăm'],
                        ['money', 'Tiền'],
                        ['phone', 'Số điện thoại'],
                        ['checkbox_group', 'Ô tick chọn'],
                        ['checkbox_other', 'Ô tick + Khác'],
                        ['signature', 'Chữ ký'],
                        ['table', 'Bảng biểu']
                    ];

                    function optionsToText(opts) {
                        if (!Array.isArray(opts)) return '';
                        return opts.map(o => (typeof o === 'object' && o !== null) ? (o.label || o.value || '') : String(o)).filter(Boolean).join(', ');
                    }

                    function makeFieldRow(f) {
                        const tr = document.createElement('tr');
                        const ftype = f.type || 'text_line';
                        const isCb = ftype === 'checkbox_group' || ftype === 'checkbox_other';
                        if (Array.isArray(f.columns)) tr._tableColumns = f.columns;
                        if (Array.isArray(f.rows)) tr._tableRows = f.rows;

                        const tdId = document.createElement('td');
                        const inId = document.createElement('input');
                        inId.type = 'text';
                        inId.className = 'form-control form-control-sm mono tpl-f-id';
                        inId.placeholder = 'vd: c01.ho_ten';
                        inId.value = f.id || '';
                        tdId.appendChild(inId);

                        const tdPage = document.createElement('td');
                        const inPage = document.createElement('input');
                        inPage.type = 'number';
                        inPage.min = '1';
                        inPage.max = '50';
                        inPage.className = 'form-control form-control-sm tpl-f-page';
                        inPage.value = f.page || 1;
                        tdPage.appendChild(inPage);

                        const tdQ = document.createElement('td');
                        const inQ = document.createElement('input');
                        inQ.type = 'text';
                        inQ.className = 'form-control form-control-sm tpl-f-q';
                        inQ.placeholder = 'Câu 1';
                        inQ.value = f.question || '';
                        tdQ.appendChild(inQ);

                        const tdLbl = document.createElement('td');
                        const inLbl = document.createElement('input');
                        inLbl.type = 'text';
                        inLbl.className = 'form-control form-control-sm tpl-f-label';
                        inLbl.placeholder = 'Nội dung câu hỏi...';
                        inLbl.value = f.label || '';
                        tdLbl.appendChild(inLbl);

                        const tdType = document.createElement('td');
                        const selType = document.createElement('select');
                        selType.className = 'form-select form-select-sm tpl-f-type';
                        FIELD_TYPES.forEach(([val, lbl]) => {
                            const opt = document.createElement('option');
                            opt.value = val;
                            opt.textContent = lbl;
                            if (val === ftype) opt.selected = true;
                            selType.appendChild(opt);
                        });
                        if (!FIELD_TYPES.some(([val]) => val === ftype)) {
                            const extraOpt = document.createElement('option');
                            extraOpt.value = ftype;
                            extraOpt.textContent = ftype;
                            extraOpt.selected = true;
                            selType.appendChild(extraOpt);
                        }
                        tdType.appendChild(selType);

                        const tdOpts = document.createElement('td');
                        const inOpts = document.createElement('input');
                        inOpts.type = 'text';
                        inOpts.className = 'form-control form-control-sm tpl-f-opts';
                        inOpts.placeholder = 'Tốt, Trung bình, Khác';
                        inOpts.value = optionsToText(f.options);
                        inOpts.disabled = !isCb;
                        tdOpts.appendChild(inOpts);

                        selType.addEventListener('change', () => {
                            inOpts.disabled = !(selType.value === 'checkbox_group' || selType.value === 'checkbox_other');
                        });

                        const tdVerb = document.createElement('td');
                        tdVerb.className = 'text-center';
                        const cbVerb = document.createElement('input');
                        cbVerb.type = 'checkbox';
                        cbVerb.className = 'form-check-input tpl-f-verbatim';
                        cbVerb.checked = Boolean(f.verbatim);
                        tdVerb.appendChild(cbVerb);

                        const tdPii = document.createElement('td');
                        tdPii.className = 'text-center';
                        const cbPii = document.createElement('input');
                        cbPii.type = 'checkbox';
                        cbPii.className = 'form-check-input tpl-f-pii';
                        cbPii.checked = Boolean(f.pii);
                        tdPii.appendChild(cbPii);

                        const tdAct = document.createElement('td');
                        tdAct.className = 'text-end text-nowrap';
                        const upBtn = document.createElement('button');
                        upBtn.type = 'button';
                        upBtn.className = 'btn btn-link btn-sm p-1 text-secondary';
                        upBtn.title = 'Lên';
                        upBtn.textContent = '↑';
                        upBtn.addEventListener('click', () => {
                            if (tr.previousElementSibling) tbodyEl.insertBefore(tr, tr.previousElementSibling);
                        });
                        const dnBtn = document.createElement('button');
                        dnBtn.type = 'button';
                        dnBtn.className = 'btn btn-link btn-sm p-1 text-secondary';
                        dnBtn.title = 'Xuống';
                        dnBtn.textContent = '↓';
                        dnBtn.addEventListener('click', () => {
                            if (tr.nextElementSibling) tbodyEl.insertBefore(tr.nextElementSibling, tr);
                        });
                        const rmBtn = document.createElement('button');
                        rmBtn.type = 'button';
                        rmBtn.className = 'btn btn-link btn-sm p-1 text-danger';
                        rmBtn.title = 'Xóa trường';
                        rmBtn.innerHTML = '<i class="bi bi-x-lg"></i>';
                        rmBtn.addEventListener('click', () => tr.remove());
                        tdAct.append(upBtn, dnBtn, rmBtn);

                        tr.append(tdId, tdPage, tdQ, tdLbl, tdType, tdOpts, tdVerb, tdPii, tdAct);
                        return tr;
                    }

                    function renderFieldRows(fields) {
                        tbodyEl.innerHTML = '';
                        const list = Array.isArray(fields) ? fields : [];
                        if (list.length === 0) {
                            tbodyEl.appendChild(makeFieldRow({ id: 'c01.noi_dung', page: 1, question: 'Câu 1', label: 'Nội dung câu hỏi 1', type: 'text_block', verbatim: true }));
                            return;
                        }
                        list.forEach(f => tbodyEl.appendChild(makeFieldRow(f)));
                    }

                    function openModal() {
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }

                    function openCreateModal(focusDocx) {
                        formEl.action = storeUrl;
                        methodEl.value = 'POST';
                        methodEl.disabled = true;
                        modalTitleEl.textContent = focusDocx ? 'Nhập Loại Phiếu Mới Từ File (.docx / .md / .pdf)' : 'Tạo Loại Phiếu Custom Mới';
                        tidEl.readOnly = false;
                        tidEl.value = '';
                        titleEl.value = '';
                        audienceEl.value = '';
                        kindEl.value = 'questionnaire';
                        pagesEl.value = '1';
                        defModelEl.value = '';
                        if (docxStatus) docxStatus.className = 'd-none';
                        if (docxInput) docxInput.value = '';
                        renderFieldRows([]);
                        openModal();
                    }

                    function openEditModal(tplId) {
                        const t = TEMPLATES_MAP[String(tplId)];
                        if (!t) return;
                        formEl.action = updateTpl.replace('__ID__', String(t.id));
                        methodEl.value = 'PUT';
                        methodEl.disabled = false;
                        modalTitleEl.textContent = 'Chỉnh Sửa Loại Phiếu: ' + String(t.template_id).toUpperCase();
                        tidEl.value = t.template_id || '';
                        tidEl.readOnly = true;
                        titleEl.value = t.title || '';
                        audienceEl.value = t.audience || '';
                        kindEl.value = t.kind || 'questionnaire';
                        pagesEl.value = String(t.pages || 1);
                        defModelEl.value = t.default_model_id ? String(t.default_model_id) : '';
                        if (docxStatus) docxStatus.className = 'd-none';
                        renderFieldRows(t.fields || []);
                        openModal();
                    }

                    document.getElementById('ocr-btn-create-tpl')?.addEventListener('click', () => openCreateModal(false));
                    document.getElementById('ocr-btn-import-docx-tpl')?.addEventListener('click', () => openCreateModal(true));
                    document.getElementById('ocr-tpl-add-field-btn')?.addEventListener('click', () => {
                        const nextIdx = tbodyEl.querySelectorAll('tr').length + 1;
                        tbodyEl.appendChild(makeFieldRow({
                            id: 'c' + String(nextIdx).padStart(2, '0') + '.tra_loi',
                            page: Math.max(1, Number(pagesEl.value || 1)),
                            question: 'Câu ' + nextIdx,
                            label: '',
                            type: 'text_line'
                        }));
                    });

                    document.querySelectorAll('.ocr-btn-edit-tpl').forEach(btn => {
                        btn.addEventListener('click', () => openEditModal(btn.dataset.tplId));
                    });

                    docxBtn?.addEventListener('click', async function () {
                        if (!docxInput || !docxInput.files || docxInput.files.length === 0) {
                            docxStatus.className = 'alert alert-warning py-2 small mb-0';
                            docxStatus.textContent = 'Vui lòng chọn 1 file .docx, .md hoặc .pdf trước khi đọc.';
                            return;
                        }
                        const pickedFile = docxInput.files[0];
                        const ext = (pickedFile.name.split('.').pop() || '').toLowerCase();
                        docxBtn.disabled = true;
                        docxStatus.className = 'alert alert-info py-2 small mb-0';
                        if (ext === 'pdf') {
                            docxStatus.textContent = 'Đang chạy OCR phân tích cấu trúc câu hỏi, ô tick và bảng từ file PDF (có thể mất vài chục giây)...';
                        } else if (ext === 'md' || ext === 'markdown') {
                            docxStatus.textContent = 'Đang đọc cấu trúc câu hỏi từ file Markdown...';
                        } else {
                            docxStatus.textContent = 'Đang phân tích cấu trúc câu hỏi từ file Word (.docx)...';
                        }
                        try {
                            const fd = new FormData();
                            fd.append('file', pickedFile);
                            if (defModelEl && defModelEl.value) {
                                fd.append('model_id', defModelEl.value);
                            }
                            const res = await fetch(parseDocxUrl, {
                                method: 'POST',
                                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                                body: fd
                            });
                            const data = await res.json();
                            if (!res.ok || !data.success || !data.template) {
                                throw new Error(data.message || 'Không trích xuất được cấu trúc từ tệp đã chọn.');
                            }
                            const tpl = data.template;
                            if (!tidEl.readOnly && tpl.template_id) tidEl.value = tpl.template_id;
                            if (tpl.title) titleEl.value = tpl.title;
                            if (tpl.audience) audienceEl.value = tpl.audience;
                            if (tpl.pages) pagesEl.value = String(tpl.pages);
                            renderFieldRows(tpl.fields || []);
                            const sourceNote = data.source_type === 'pdf_ocr'
                                ? (' từ PDF qua OCR' + (data.model_name ? ' (' + data.model_name + ')' : ''))
                                : (data.source_type === 'markdown' ? ' từ Markdown' : ' từ .docx');
                            docxStatus.className = 'alert alert-success py-2 small mb-0';
                            docxStatus.textContent = 'Đã trích xuất ' + (tpl.fields || []).length + ' trường/câu hỏi' + sourceNote + '. Hãy rà lại rồi bấm Lưu loại phiếu.';
                        } catch (err) {
                            docxStatus.className = 'alert alert-danger py-2 small mb-0';
                            docxStatus.textContent = err.message || 'Lỗi khi đọc cấu trúc tệp.';
                        } finally {
                            docxBtn.disabled = false;
                        }
                    });

                    formEl.addEventListener('submit', function () {
                        const rows = Array.from(tbodyEl.querySelectorAll('tr')).map(tr => {
                            const ftype = tr.querySelector('.tpl-f-type')?.value || 'text_line';
                            const item = {
                                id: tr.querySelector('.tpl-f-id')?.value.trim() || '',
                                page: Number(tr.querySelector('.tpl-f-page')?.value || 1),
                                question: tr.querySelector('.tpl-f-q')?.value.trim() || '',
                                label: tr.querySelector('.tpl-f-label')?.value.trim() || '',
                                type: ftype,
                                options_text: tr.querySelector('.tpl-f-opts')?.value || '',
                                verbatim: Boolean(tr.querySelector('.tpl-f-verbatim')?.checked),
                                pii: Boolean(tr.querySelector('.tpl-f-pii')?.checked)
                            };
                            if (ftype === 'table') {
                                if (Array.isArray(tr._tableColumns)) item.columns = tr._tableColumns;
                                if (Array.isArray(tr._tableRows)) item.rows = tr._tableRows;
                            }
                            return item;
                        }).filter(r => r.label !== '' || r.id !== '');
                        fieldsJsonEl.value = JSON.stringify(rows);
                    });

                    const editParam = new URLSearchParams(window.location.search).get('edit');
                    if (editParam && TEMPLATES_MAP[editParam]) {
                        openEditModal(editParam);
                    }
                });
            </script>
        @endpush
    @endif
@endsection
