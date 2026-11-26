@extends('layouts.labeler')

@section('title', 'Chi Tiết Mẫu Phiếu - ' . strtoupper($template->template_id))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    <div class="ocr-page">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-layout-text-window-reverse text-primary me-2"></i>
                    Chi Tiết Mẫu Phiếu
                </h4>
                <p class="page-subtitle">
                    Mẫu phiếu / <strong>{{ strtoupper($template->template_id) }} · {{ $template->title }}</strong> / Trang {{ $pageNo }} trên {{ $totalPages }}
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ route('labeler.ocr.templates.index') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left"></i>
                    <span>Quay lại</span>
                </a>
                <span class="ocr-badge ocr-badge-ready mono">Phiên bản v{{ $template->version }}</span>
                @if (auth()->user()?->isAdmin())
                    <a href="{{ route('labeler.ocr.templates.index', ['edit' => $template->id]) }}" class="btn btn-primary-gradient">
                        <i class="bi bi-pencil-square"></i>
                        <span>Chỉnh sửa câu hỏi &amp; mô hình</span>
                    </a>
                @endif
            </div>
        </div>

        <div class="ocr-shell ocr-shell-split">
            <!-- Trái: Trình xem trang mẫu & khung trường (mockup 01) -->
            <div class="ocr-canvas-stage">
                <div class="d-flex flex-wrap justify-content-between align-items-center w-100 gap-2" style="max-width: 640px;">
                    <div class="ocr-chip-row">
                        @for ($p = 1; $p <= $totalPages; $p++)
                            <a href="{{ route('labeler.ocr.templates.show', ['template' => $template->id, 'page' => $p]) }}"
                                class="ocr-chip {{ $p === $pageNo ? 'is-active' : '' }}" style="height: 34px; padding: 0 12px;">
                                Trang {{ $p }}
                            </a>
                        @endfor
                    </div>
                </div>
                @php
                    $layoutFields = collect($template->schema['fields'] ?? [])->filter(fn ($f) => ($f['page'] ?? 1) == $pageNo)->values();
                @endphp
                <div id="ocr-layout-editor" class="w-100" style="max-width:640px"
                     data-image="{{ route('labeler.ocr.templates.image', [$template, $pageNo]) }}"
                     data-width="{{ $template->schema['page_size_px'][0] ?? 1654 }}"
                     data-height="{{ $template->schema['page_size_px'][1] ?? 2339 }}"
                     data-save="{{ auth()->user()->isAdmin() ? route('labeler.ocr.templates.boxes', [$template, $pageNo]) : '' }}"
                     data-csrf="{{ csrf_token() }}">
                    <label class="form-label" for="ocr-layout-field">Trường trên ảnh mẫu</label>
                    <select id="ocr-layout-field" class="form-select mb-2">
                        @foreach ($layoutFields as $f)
                            <option value="{{ $f['id'] }}" data-box="{{ json_encode($f['bbox'] ?? null) }}" @selected(request('field') === $f['id'])>{{ $f['id'] }} · {{ $f['label'] ?? '' }}</option>
                        @endforeach
                    </select>
                    <canvas class="w-100 border bg-white" style="touch-action:none" aria-label="Vị trí trường trên ảnh mẫu"></canvas>
                    @if (auth()->user()->isAdmin())
                        <p class="small">Kéo trên ảnh để vẽ khung. Kéo trong khung để di chuyển hoặc kéo góc dưới phải để đổi kích thước.</p>
                        <button id="ocr-layout-save" class="btn btn-primary" disabled>Lưu phiên bản mẫu mới</button>
                    @endif
                    <span role="status" class="small"></span>
                </div>
            </div>

            <!-- Phải: Thuộc tính trường & danh sách trường trên trang (mockup 01) -->
            <div class="ocr-shell-side-wide">
                <div class="p-4 border-bottom d-flex flex-column gap-3" style="border-color: var(--ocr-divider) !important;">
                    <div class="ocr-section-kicker">Trường đang chọn</div>
                    @if ($selectedField)
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label mb-1">Mã trường</label>
                                <input type="text" class="form-control mono" value="{{ $selectedField['id'] }}" readonly>
                            </div>
                            <div class="col-6">
                                <label class="form-label mb-1">Kiểu dữ liệu</label>
                                <input type="text" class="form-control" value="{{ $selectedField['type'] }}" readonly>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-3 pt-1">
                            <label class="d-flex align-items-center gap-2 mb-0">
                                <input class="form-check-input mt-0" type="checkbox" {{ $selectedField['verbatim'] ? 'checked' : '' }} disabled>
                                <span>Ghi nguyên văn</span>
                            </label>
                            <label class="d-flex align-items-center gap-2 mb-0">
                                <input class="form-check-input mt-0" type="checkbox" {{ $selectedField['pii'] ? 'checked' : '' }} disabled>
                                <span>Dữ liệu cá nhân (PII)</span>
                            </label>
                        </div>
                    @else
                        <div class="text-muted">Chọn một khung bên trái hoặc từ danh sách bên dưới để xem cấu hình trường.</div>
                    @endif
                </div>

                <div class="p-4 pb-2">
                    <div class="ocr-section-kicker mb-2">Các trường trên trang {{ $pageNo }}</div>
                    <div class="d-grid px-2 py-1 text-muted fw-semibold" style="grid-template-columns: 160px 1fr 56px; font-size: 12px;">
                        <span>MÃ TRƯỜNG</span>
                        <span>KIỂU</span>
                        <span>VÙNG</span>
                    </div>
                    <div class="d-flex flex-column">
                        @forelse ($pageFields as $field)
                            @php
                                $isActive = $selectedField && $selectedField['id'] === $field['id'];
                            @endphp
                            <a href="{{ route('labeler.ocr.templates.show', ['template' => $template->id, 'page' => $pageNo, 'field' => $field['id']]) }}"
                                class="ocr-field-list-row {{ $isActive ? 'is-active' : '' }}">
                                <span class="mono text-truncate" title="{{ $field['id'] }}">{{ $field['id'] }}</span>
                                <span class="text-truncate">{{ $field['type'] }}</span>
                                <span>{{ $field['regions'] }}</span>
                            </a>
                        @empty
                            <div class="text-muted py-3 px-2">Không có trường nào trên trang này.</div>
                        @endforelse
                    </div>
                </div>

                @if (auth()->user()->isAdmin())
                    <form method="post" class="p-4" enctype="multipart/form-data" action="{{ route('labeler.ocr.templates.reference', [$template,$pageNo]) }}">
                        @csrf
                        <label>Ảnh mẫu trắng của trang {{ $pageNo }} (PNG)
                            <input class="form-control" type="file" name="image" accept="image/png" required>
                        </label>
                        <button class="btn btn-outline-primary mt-2">Tạo phiên bản dùng ảnh này</button>
                    </form>
                @endif
                <form class="p-4" method="post" enctype="multipart/form-data" action="{{ route('labeler.ocr.templates.markdown', $template) }}">
                    @csrf
                    <label for="ocr-markdown-file">Nhập phiếu từ Markdown đã xuất</label>
                    <input type="file" class="form-control my-2" id="ocr-markdown-file" name="markdown" accept=".md,text/markdown" required>
                    <button class="btn btn-outline-primary">Tạo phiếu để đối soát</button>
                </form>
                <div class="p-4 mt-auto">
                    <div class="ocr-code-preview">{{ $markdownPreview }}</div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/ocr/template-layout.js') }}"></script>
@endpush
