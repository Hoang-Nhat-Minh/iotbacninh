@extends('layouts.labeler')

@section('title', 'Đối Soát OCR - ' . ($form->code ?: '#OCR-' . $form->id))

@push('styles')
    <link rel="stylesheet" href="{{ asset('vendor/ocr/quill.snow.css') }}">
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}?v={{ @filemtime(public_path('css/ocr.css')) ?: 1 }}">
@endpush

@section('content')
    <div class="ocr-page" id="ocr-workspace-root"
        data-collab-url="{{ config('services.ocr.collab_url') }}"
        data-collab-token="{{ route('labeler.ocr.collab.token', $form) }}"
        data-user-id="{{ auth()->id() }}"
        data-form-id="{{ $form->id }}"
        data-data-url="{{ route('labeler.ocr.forms.data', $form) }}"
        data-save-field-template="{{ route('labeler.ocr.forms.fields.save', ['form' => $form->id, 'field' => '__FIELD__']) }}"
        data-approve-page-template="{{ route('labeler.ocr.forms.pages.approve', ['form' => $form->id, 'pageNo' => '__PAGE__']) }}"
        data-assign-page-template="{{ route('labeler.ocr.forms.pages.assign', ['form' => $form->id, 'pageNo' => '__PAGE__']) }}"
        data-marks-url="{{ route('labeler.ocr.marks.store') }}"
        data-mark-comment-template="{{ route('labeler.ocr.marks.comments.store', ['mark' => '__MARK__']) }}"
        data-mark-resolve-template="{{ route('labeler.ocr.marks.resolve', ['mark' => '__MARK__']) }}"
        data-mark-delete-template="{{ route('labeler.ocr.marks.destroy', ['mark' => '__MARK__']) }}"
        data-reocr-url="{{ route('labeler.ocr.forms.reocr', $form) }}"
        data-extract-fields-url="{{ route('labeler.ocr.forms.extract_fields', $form) }}"
        data-save-template-url="{{ $canSync ? route('labeler.ocr.forms.save_template', $form) : '' }}"
        data-apply-result-template="{{ route('labeler.ocr.forms.fields.apply_result', ['form' => $form->id, 'field' => '__FIELD__', 'result' => '__RESULT__']) }}"
        data-csrf="{{ csrf_token() }}"
        data-low-conf-threshold="{{ $lowConfThreshold }}"
        data-can-view-pii="{{ $canViewPii ? '1' : '0' }}"
        data-can-approve="{{ $canApprove ? '1' : '0' }}"
        data-can-sync="{{ $canSync ? '1' : '0' }}">

        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-layout-split text-primary me-2"></i>
                    Đối Soát Phiếu OCR
                </h4>
                <p class="page-subtitle">
                    <a href="{{ route('labeler.ocr.index') }}" class="text-decoration-none">Phiếu khảo sát</a> /
                    <strong id="ocr-ws-form-title">{{ $form->code ?: '#OCR-' . $form->id }}</strong>
                    <span id="ocr-ws-form-meta">{{ $form->location ? ' · ' . $form->location : '' }}</span>
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <span id="ocr-ws-form-status-badge" class="ocr-badge ocr-badge-{{ $form->status }}">
                    {{ __('ocr.form_statuses.' . $form->status, [], 'vi') }}
                </span>

                <a class="btn btn-outline-secondary" href="{{ route('labeler.ocr.forms.history', $form) }}">Lịch sử</a>
                <a class="btn btn-outline-secondary" href="{{ route('labeler.ocr.export.index', ['form' => $form->id]) }}">Xuất phiếu</a>
                <span id="ocr-presence" class="small"></span>

                <button type="button" class="ocr-autosave-pill is-idle" id="ocr-btn-save-page" title="Tự động lưu sau khi ngừng gõ (nhấn để lưu ngay hoặc Ctrl+S)">
                    <i class="bi bi-cloud-check" data-role="save-icon"></i>
                    <span id="ocr-ws-save-indicator">Tự động lưu</span>
                </button>

                @if ($models->isNotEmpty())
                    <div class="d-inline-flex align-items-center gap-1">
                        <select id="ocr-reocr-model" class="form-select form-select-sm" style="width: auto; max-width: 230px; min-height: 36px;" title="Chọn mô hình OCR lại">
                            @foreach ($models as $m)
                                <option value="{{ $m->id }}" {{ (int) ($defaultModelId ?? 0) === (int) $m->id ? 'selected' : '' }}>
                                    [{{ $m->kind === 'online' ? 'Online' : 'Local' }}] {{ $m->name }}
                                </option>
                            @endforeach
                        </select>
                        <button type="button" class="btn btn-outline-secondary" id="ocr-btn-reocr-page" title="Chạy OCR lại cho các trường trên trang hiện tại">
                            <i class="bi bi-stars"></i>
                            <span>OCR lại trang</span>
                        </button>
                    </div>
                @elseif ($canApprove)
                    <a href="{{ route('labeler.ocr.models.index') }}"
                        class="ocr-badge ocr-badge-needs_review text-decoration-none"
                        title="Chưa có mô hình OCR nào đang bật — bấm để mở trang Mô hình OCR">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <span>Chưa bật mô hình OCR</span>
                    </a>
                @else
                    <span class="ocr-badge ocr-badge-needs_review"
                        title="Liên hệ quản trị viên để bật mô hình OCR">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <span>Chưa bật mô hình OCR</span>
                    </span>
                @endif

                @if ($canSync)
                    <button type="button" class="btn btn-outline-primary d-none" id="ocr-btn-save-template" data-bs-toggle="modal" data-bs-target="#ocrSaveTemplateModal" title="Lưu cấu trúc biểu mẫu tự động tạo thành mẫu phiếu tái sử dụng">
                        <i class="bi bi-bookmark-plus"></i>
                        <span>Lưu thành mẫu</span>
                    </button>
                @endif

                <button type="button" class="btn btn-outline-secondary" id="ocr-btn-open-assign" data-bs-toggle="modal" data-bs-target="#ocrAssignPageModal" title="Gán lại mẫu phiếu hoặc số trang">
                    <i class="bi bi-file-earmark-check"></i>
                    <span>Gán trang</span>
                </button>

                @if ($canApprove)
                    <button type="button" class="btn btn-success-gradient px-3" id="ocr-btn-approve-page">
                        <i class="bi bi-check-circle-fill"></i>
                        <span>Duyệt cả trang</span>
                    </button>
                @else
                    <span class="ocr-badge ocr-badge-edited" title="Mọi chỉnh sửa được tự động lưu nháp; chỉ Quản trị viên mới có thẩm quyền duyệt chốt phiếu">
                        <i class="bi bi-shield-lock me-1"></i>Tự lưu · Chờ Quản trị viên duyệt
                    </span>
                @endif

                <form action="{{ route('labeler.ocr.forms.destroy', $form) }}" method="POST" class="m-0"
                    data-confirm="Xóa phiếu {{ $form->code ?: '#OCR-' . $form->id }} cùng toàn bộ ảnh và dữ liệu OCR?"
                    onsubmit="return confirm(this.dataset.confirm);">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger" title="Xóa phiếu này">
                        <i class="bi bi-trash"></i>
                    </button>
                </form>
            </div>
        </div>

        <div id="ocr-freeform-extract-banner" class="alert alert-info d-none align-items-center justify-content-between gap-2 mb-3">
            <div>
                <i class="bi bi-magic me-1"></i>
                Phiếu OCR tự do này đang hiển thị dưới dạng văn bản thô. Bạn có thể tự động tách các câu hỏi, trường thông tin, ô tick và bảng thành biểu mẫu cấu trúc ngay mà không cần chạy lại OCR.
            </div>
            <button type="button" class="btn btn-primary btn-sm fw-semibold text-nowrap" id="ocr-btn-extract-fields">
                <i class="bi bi-layout-text-window-reverse me-1"></i>Tách thành biểu mẫu
            </button>
        </div>

        <div id="ocr-assign-banner" class="alert alert-warning d-none align-items-center justify-content-between gap-2 mb-3">
            <div>
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                Trang hiện tại chưa chắc mẫu/số trang (<code>needs_assignment</code>). Vui lòng xác nhận lại trước khi duyệt.
            </div>
            <button type="button" class="btn btn-warning btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#ocrAssignPageModal">
                Chọn mẫu / trang
            </button>
        </div>

        <div class="ocr-shell ocr-ws-shell" id="ocr-ws-split-container">
            <!-- Bên trái: Trình xem ảnh Konva (mockup 03 & 04) -->
            <div class="ocr-ws-pane ocr-ws-left" id="ocr-ws-left">
                <div class="ocr-ws-toolbar">
                    <div class="d-flex align-items-center gap-1 flex-wrap">
                        <button type="button" class="btn btn-light btn-sm ocr-ws-icon-btn" id="ocr-zoom-out" title="Thu nhỏ">−</button>
                        <span class="ocr-ws-zoom-label" id="ocr-zoom-pct">100%</span>
                        <button type="button" class="btn btn-light btn-sm ocr-ws-icon-btn" id="ocr-zoom-in" title="Phóng to">+</button>
                        <button type="button" class="btn btn-light btn-sm ocr-ws-icon-btn" id="ocr-rotate-btn" title="Xoay 90°">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-fit-btn">Vừa khung</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-marquee-btn" title="Kéo khung để đối chiếu hoặc tô màu (hoặc giữ Shift + kéo)">
                            <i class="bi bi-bounding-box-circles"></i>
                            <span>Quét vùng</span>
                        </button>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <label class="d-flex align-items-center gap-1 small mb-0">
                            <input type="checkbox" class="form-check-input mt-0" id="ocr-toggle-boxes" checked>
                            <span>Khung OCR</span>
                        </label>
                        <select id="ocr-variant-select" class="form-select form-select-sm" style="width: auto; min-height: 32px;">
                            <option value="aligned">Ảnh đã căn</option>
                            <option value="original">Ảnh gốc</option>
                        </select>
                        <div class="d-flex align-items-center gap-1">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-prev-page" title="Trang trước">
                                <i class="bi bi-chevron-left"></i>
                            </button>
                            <select id="ocr-page-select" class="form-select form-select-sm fw-semibold" style="width: auto; min-height: 32px;" aria-label="Chọn trang">
                                <option value="1">Trang 1 / 1</option>
                            </select>
                            <span class="d-none" id="ocr-page-indicator">Trang 1 / 1</span>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-next-page" title="Trang sau">
                                <i class="bi bi-chevron-right"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="ocr-ws-stage-wrap" id="ocr-konva-wrap">
                    <div id="ocr-konva-container"></div>
                    <div id="ocr-konva-empty" class="ocr-ws-empty d-none">
                        <i class="bi bi-image fs-1 text-muted d-block mb-2"></i>
                        <div class="fw-semibold">Chưa có ảnh trang cho phiếu này</div>
                        <div class="small text-muted">Hãy tải ảnh phiếu lên hoặc kiểm tra tiến độ xử lý.</div>
                    </div>
                </div>
            </div>

            <!-- Bên phải: Phiếu có cấu trúc (đồng bộ theo trang hiện tại) -->
            <div class="ocr-ws-pane ocr-ws-right" id="ocr-ws-right">
                <div class="ocr-ws-toolbar">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="ocr-scope-switch" id="ocr-page-scope-switch" role="group" aria-label="Phạm vi hiển thị câu hỏi">
                            <button type="button" class="ocr-scope-btn is-active" data-scope="page" id="ocr-scope-page-btn">Trang 1</button>
                            <button type="button" class="ocr-scope-btn" data-scope="all" id="ocr-scope-all-btn">Cả phiếu</button>
                        </div>

                        <div class="ocr-chip-row" id="ocr-right-filters">
                            <button type="button" class="ocr-chip is-active" data-filter="all" style="height: 32px; padding: 0 10px; font-size: 13px;">
                                Tất cả (<span id="ocr-count-all">0</span>)
                            </button>
                            <button type="button" class="ocr-chip is-warning" data-filter="review" style="height: 32px; padding: 0 10px; font-size: 13px;">
                                Cần xem (<span id="ocr-count-review">0</span>)
                            </button>
                            <button type="button" class="ocr-chip" data-filter="approved" style="height: 32px; padding: 0 10px; font-size: 13px;">
                                Đã duyệt (<span id="ocr-count-approved">0</span>)
                            </button>
                        </div>
                    </div>

                    <div class="small text-muted d-none d-xxl-block">
                        <code>Alt+↓/↑</code> nhảy chỗ vàng/đỏ · <code>Alt+M</code> đánh dấu chữ đang bôi · <code>Ctrl+S</code> lưu ngay @if ($canApprove) · <code>Ctrl+Enter</code> duyệt @endif
                    </div>
                </div>

                <div class="ocr-ws-fields-scroll" id="ocr-fields-container">
                    <div class="text-center py-5 text-muted">Đang tải dữ liệu đối soát...</div>
                </div>

                <!-- Bản đồ dấu toàn phiếu (mockup 05) -->
                <div class="ocr-mark-map-panel">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="ocr-section-kicker" id="ocr-mark-map-title">Bản đồ dấu trên các trang</span>
                        <span class="small text-muted">Click vạch màu để nhảy tới</span>
                    </div>
                    <div class="ocr-mark-map-track" id="ocr-mark-map-track"></div>
                </div>
            </div>
        </div>

        <!-- Thanh công cụ nổi chọn màu đánh dấu & OCR vùng khoanh (mockup 05) -->
        <div class="ocr-mark-toolbar d-none" id="ocr-mark-toolbar" role="toolbar" aria-label="Đánh dấu màu và OCR vùng">
            <div class="ocr-mark-toolbar-row">
                <button type="button" class="ocr-swatch is-red" data-color="red" title="Đỏ: cần hỏi lại"></button>
                <button type="button" class="ocr-swatch is-orange" data-color="orange" title="Cam: nghi ngờ / nhờ xem chéo"></button>
                <button type="button" class="ocr-swatch is-green" data-color="green" title="Xanh lá: đã duyệt"></button>
                <button type="button" class="ocr-swatch is-purple" data-color="purple" title="Tím: từ địa phương"></button>
                <span class="ocr-toolbar-sep"></span>
                <input type="text" id="ocr-mark-note-input" class="ocr-toolbar-note" placeholder="Ghi chú (tuỳ chọn)…">
                <button type="button" class="btn btn-sm text-white" id="ocr-mark-close-btn" title="Đóng">×</button>
            </div>
            <div class="ocr-mark-toolbar-row ocr-region-ocr-row d-none" id="ocr-region-ocr-row">
                <span class="small text-white-50 text-nowrap" title="Chọn trường để điền kết quả từ vùng vừa khoanh">
                    <i class="bi bi-crop me-1"></i>Trường:
                </span>
                <select id="ocr-region-field-select" class="ocr-toolbar-select" title="Trường nhận kết quả OCR"></select>
                <button type="button" class="btn btn-sm btn-primary ocr-region-btn" id="ocr-btn-reocr-region" title="Cắt đúng vùng vừa khoanh trên ảnh hiện tại và chạy OCR">
                    <i class="bi bi-stars"></i>
                    <span>OCR vùng này</span>
                </button>
            </div>
        </div>

        @if ($canSync)
            <!-- Modal lưu biểu mẫu tự sinh thành Mẫu phiếu tái sử dụng -->
            <div class="modal fade" id="ocrSaveTemplateModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold">Lưu Cấu Trúc Thành Mẫu Phiếu</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                        </div>
                        <div class="modal-body d-flex flex-column gap-3">
                            <div id="ocr-save-tpl-error" class="alert alert-danger py-2 small mb-0 d-none"></div>
                            <div>
                                <label class="form-label" for="ocr-save-tpl-id">Mã loại phiếu <span class="text-danger">*</span></label>
                                <input type="text" id="ocr-save-tpl-id" class="form-control mono" maxlength="64" placeholder="vd: phieu_21">
                                <div class="form-text">Chữ thường, số, gạch dưới <code>_</code> hoặc gạch ngang <code>-</code>.</div>
                            </div>
                            <div>
                                <label class="form-label" for="ocr-save-tpl-title">Tên loại phiếu <span class="text-danger">*</span></label>
                                <input type="text" id="ocr-save-tpl-title" class="form-control" maxlength="255" placeholder="Ví dụ: Phiếu khảo sát...">
                            </div>
                            <div>
                                <label class="form-label" for="ocr-save-tpl-audience">Đối tượng khảo sát (tuỳ chọn)</label>
                                <input type="text" id="ocr-save-tpl-audience" class="form-control" maxlength="255" placeholder="Ví dụ: Hộ nông dân">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Hủy</button>
                            <button type="button" class="btn btn-primary-gradient" id="ocr-save-tpl-confirm-btn">
                                <i class="bi bi-check-lg"></i> Lưu mẫu phiếu
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <!-- Modal gán mẫu / số trang (Phase 1) -->
        <div class="modal fade" id="ocrAssignPageModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold">Gán Mẫu Phiếu &amp; Số Trang</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="ocr-assign-template">Mẫu phiếu</label>
                            <select id="ocr-assign-template" class="form-select">
                                @foreach ($templates as $tpl)
                                    <option value="{{ $tpl->template_id }}" {{ $form->template_id === $tpl->template_id ? 'selected' : '' }}>
                                        {{ strtoupper($tpl->template_id) }} · {{ $tpl->title }} ({{ $tpl->pages }} trang)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="ocr-assign-page-no">Số trang đúng trên mẫu</label>
                            <input type="number" id="ocr-assign-page-no" class="form-control" min="1" max="50" value="1">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Hủy</button>
                        <button type="button" class="btn btn-primary-gradient" id="ocr-assign-save-btn">Lưu phân trang</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('vendor/ocr/konva.min.js') }}"></script>
    <script src="{{ asset('vendor/ocr/quill.js') }}"></script>
    <script src="{{ asset('vendor/ocr/split.min.js') }}"></script>
    @if (config('services.ocr.collab_url'))
        <script src="{{ asset('vendor/ocr/yjs.min.js') }}"></script>
        <script src="{{ asset('js/ocr/collaboration.js') }}"></script>
    @endif
    <script src="{{ asset('js/ocr/workspace.js') }}?v={{ @filemtime(public_path('js/ocr/workspace.js')) ?: 1 }}"></script>
@endpush
