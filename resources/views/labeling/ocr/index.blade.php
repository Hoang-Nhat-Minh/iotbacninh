@extends('layouts.labeler')

@section('title', 'Số Hoá Phiếu (OCR) - Danh Sách Phiếu Khảo Sát')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    <div class="ocr-page" id="ocr-upload-config"
        data-upload-url="{{ route('labeler.ocr.upload') }}"
        data-progress-url="{{ route('labeler.ocr.progress', array_filter(['template_id' => request('template_id'), 'search' => request('search')])) }}"
        data-defaults-url="{{ route('labeler.ocr.upload_defaults') }}"
        data-csrf="{{ csrf_token() }}"
        data-has-active="{{ $activeJobsCount > 0 ? '1' : '0' }}">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-file-earmark-text-fill text-primary me-2"></i>
                    Phiếu Khảo Sát (OCR)
                </h4>
                <p class="page-subtitle">
                    Đợt điều tra / <strong>Bắc Ninh · Phiếu B1–B4{{ $canViewPii ? ' & DS5/DS6' : '' }}</strong>
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <form action="{{ route('labeler.ocr.index') }}" method="GET" class="ocr-search-box m-0">
                    @if (request('status'))
                        <input type="hidden" name="status" value="{{ request('status') }}">
                    @endif
                    @if (request('template_id'))
                        <input type="hidden" name="template_id" value="{{ request('template_id') }}">
                    @endif
                    <i class="bi bi-search"></i>
                    <input type="text" name="search" value="{{ request('search') }}"
                        placeholder="Tìm mã phiếu, điều tra viên, thôn…" aria-label="Tìm phiếu">
                    @if (request('search'))
                        <a href="{{ route('labeler.ocr.index', array_filter(['status' => request('status'), 'template_id' => request('template_id')])) }}"
                            class="text-muted text-decoration-none" title="Xóa từ khóa">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    @endif
                </form>

                <span class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }}">
                    <span class="ocr-dot"></span>
                    {{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}
                </span>

                @if ($activeJobsCount > 0)
                    <span class="ocr-badge ocr-badge-ready" id="ocr-active-jobs-badge">
                        <i class="bi bi-hourglass-split"></i>
                        <span id="ocr-active-jobs-text">Đang OCR {{ $activeJobsCount }} tác vụ</span>
                    </span>
                @endif
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        @php
            $currentStatus = (string) request('status', '');
            $currentTemplate = (string) request('template_id', '');
            $currentSearch = (string) request('search', '');
            $chipDefs = [
                '' => ['label' => 'Tất cả', 'count' => $statusCounts['all'] ?? 0],
                'pending' => ['label' => 'Chờ OCR', 'count' => $statusCounts['pending'] ?? 0],
                'ready' => ['label' => 'Đang đối soát', 'count' => $statusCounts['ready'] ?? 0],
                'needs_review' => ['label' => 'Cần hỏi lại', 'count' => $statusCounts['needs_review'] ?? 0],
                'approved' => ['label' => 'Đã duyệt', 'count' => $statusCounts['approved'] ?? 0],
            ];
            if (($statusCounts['error'] ?? 0) > 0 || $currentStatus === 'error') {
                $chipDefs['error'] = ['label' => 'Lỗi', 'count' => $statusCounts['error'] ?? 0];
            }
        @endphp

        <div class="ocr-shell ocr-shell-split">
            <!-- Cột trái: Chip lọc, thao tác hàng loạt & bảng danh sách phiếu -->
            <div class="ocr-shell-main">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="ocr-chip-row">
                        @foreach ($chipDefs as $statusKey => $chip)
                            @php
                                $chipUrl = route('labeler.ocr.index', array_filter([
                                    'status' => $statusKey !== '' ? $statusKey : null,
                                    'template_id' => $currentTemplate !== '' ? $currentTemplate : null,
                                    'search' => $currentSearch !== '' ? $currentSearch : null,
                                ]));
                            @endphp
                            <a href="{{ $chipUrl }}"
                                class="ocr-chip {{ $currentStatus === $statusKey ? 'is-active' : '' }} {{ $statusKey === 'error' && $currentStatus !== 'error' ? 'is-warning' : '' }}">
                                <span>{{ $chip['label'] }}</span>
                                <span class="ocr-chip-count" data-status-chip-count="{{ $statusKey !== '' ? $statusKey : 'all' }}">({{ $chip['count'] }})</span>
                            </a>
                        @endforeach
                    </div>

                    <form action="{{ route('labeler.ocr.index') }}" method="GET" class="m-0">
                        @if ($currentStatus !== '')
                            <input type="hidden" name="status" value="{{ $currentStatus }}">
                        @endif
                        @if ($currentSearch !== '')
                            <input type="hidden" name="search" value="{{ $currentSearch }}">
                        @endif
                        <select name="template_id" class="form-select" onchange="this.form.submit()" aria-label="Lọc theo mẫu phiếu">
                            <option value="">Tất cả loại phiếu</option>
                            <option value="freeform" {{ $currentTemplate === 'freeform' ? 'selected' : '' }}>
                                FREEFORM · OCR tự do (không theo mẫu)
                            </option>
                            @foreach ($templates as $tpl)
                                <option value="{{ $tpl->template_id }}" {{ $currentTemplate === $tpl->template_id ? 'selected' : '' }}>
                                    {{ strtoupper($tpl->template_id) }} · {{ $tpl->title }}
                                </option>
                            @endforeach
                        </select>
                    </form>
                </div>

                <!-- Thanh xóa hàng loạt (chỉ hiện khi tick chọn ≥ 1 phiếu) -->
                <div id="ocr-bulk-bar" class="ocr-bulk-bar d-none">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-check2-square text-primary"></i>
                        <span>Đã chọn <strong id="ocr-bulk-count">0</strong> phiếu</span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-bulk-clear-btn">Bỏ chọn</button>
                        <button type="button" class="btn btn-danger btn-sm" id="ocr-bulk-delete-btn">
                            <i class="bi bi-trash"></i>
                            <span>Xóa đã chọn</span>
                        </button>
                    </div>
                </div>

                <form id="ocr-bulk-delete-form" action="{{ route('labeler.ocr.forms.bulk_destroy') }}" method="POST" class="d-none">
                    @csrf
                    <div id="ocr-bulk-delete-inputs"></div>
                </form>

                <div class="table-responsive">
                    <table class="ocr-table">
                        <thead>
                            <tr>
                                <th style="width: 36px;">
                                    <input type="checkbox" class="form-check-input" id="ocr-select-all" aria-label="Chọn tất cả phiếu">
                                </th>
                                <th style="width: 155px;">Mã phiếu</th>
                                <th>Thông tin phiếu</th>
                                <th style="width: 155px;">Trạng thái</th>
                                <th style="width: 170px;">Tiến độ</th>
                                <th class="text-end" style="width: 190px;">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($forms as $form)
                                @php
                                    $totalFields = (int) ($form->fields_count ?? 0);
                                    $approvedFields = (int) ($form->approved_fields_count ?? 0);
                                    $reviewedFields = (int) ($form->reviewed_fields_count ?? $approvedFields);
                                    $pct = $form->status === 'approved'
                                        ? 100
                                        : ($totalFields > 0 ? (int) round(($reviewedFields / $totalFields) * 100) : 0);
                                    $yellowCount = (int) ($form->low_conf_fields_count ?? 0);
                                    $redCount = (int) ($form->red_marks_count ?? 0);
                                    $displayCode = $form->code ?: '#OCR-' . $form->id;
                                    $sourceName = is_array($form->meta) ? ($form->meta['source_filename'] ?? null) : null;
                                    $errDetail = $formErrors[$form->id] ?? null;
                                    $jobInfo = $formJobProgress[$form->id] ?? null;
                                    $isRunningOcr = in_array($form->status, ['pending', 'processing'], true);
                                    $jobStatus = is_array($jobInfo) ? (string) ($jobInfo['status'] ?? '') : '';
                                    $isQueuedOcr = $isRunningOcr && ($jobStatus === 'queued' || ($jobStatus === '' && $form->status === 'pending'));
                                    $isProcessingOcr = $isRunningOcr && ! $isQueuedOcr;
                                    $effectiveStatus = $isProcessingOcr ? 'processing' : $form->status;
                                    $statusLabel = __('ocr.form_statuses.' . $effectiveStatus, [], 'vi');
                                    $badgeClass = 'ocr-badge-' . $effectiveStatus;
                                    $ocrPct = $isQueuedOcr
                                        ? 0
                                        : ($isProcessingOcr ? max(5, (int) ($jobInfo['progress'] ?? 15)) : ($form->status === 'error' ? 100 : $pct));
                                    $ocrPagesDone = (int) ($jobInfo['pages_done'] ?? 0);
                                    $ocrTotalPages = (int) ($jobInfo['total_pages'] ?? 0);
                                    $progressTooltip = $isQueuedOcr
                                        ? (string) ($jobInfo['stage'] ?? 'Đang chờ hàng đợi...')
                                        : ($isProcessingOcr
                                            ? (string) ($jobInfo['stage'] ?? 'Đang xử lý OCR...')
                                            : ($form->status === 'error'
                                                ? ($errDetail ?: 'Xử lý OCR thất bại')
                                                : "Tiến độ đối soát: {$reviewedFields}/{$totalFields} trường đã sửa/duyệt ({$approvedFields} đã duyệt)"));
                                    $barStateClass = match (true) {
                                        $form->status === 'approved' => 'is-done',
                                        $form->status === 'error' => 'is-error',
                                        $isProcessingOcr => 'is-running',
                                        default => '',
                                    };
                                @endphp
                                <tr data-form-id="{{ $form->id }}" data-ocr-pending="{{ $isRunningOcr ? '1' : '0' }}">
                                    <td>
                                        <input type="checkbox" class="form-check-input ocr-form-select-cb" value="{{ $form->id }}"
                                            aria-label="Chọn phiếu {{ $displayCode }}">
                                    </td>
                                    <td>
                                        <a href="{{ route('labeler.ocr.forms.show', $form) }}" class="text-decoration-none text-dark d-block">
                                            <div class="mono fw-semibold text-primary" data-form-code="{{ $form->id }}">{{ $displayCode }}</div>
                                            <div class="text-muted small" data-form-meta="{{ $form->id }}">
                                                {{ strtoupper($form->template_id) }}
                                                @if ($form->pages_count > 0)
                                                    · {{ $form->pages_count }} trang
                                                @endif
                                            </div>
                                        </a>
                                    </td>
                                    <td>
                                        <div>
                                            <span>{{ $form->location ?: ($sourceName ?: 'Chưa rõ địa điểm') }}</span>
                                            <span class="text-muted"> · {{ $form->surveyor ?: ($form->creator->name ?? 'Chưa rõ') }}</span>
                                        </div>
                                        @if ($sourceName && $form->location)
                                            <div class="small text-muted text-truncate" style="max-width: 280px;" title="{{ $sourceName }}">
                                                <i class="bi bi-paperclip"></i> {{ $sourceName }}
                                            </div>
                                        @endif
                                        <div class="small text-danger text-truncate mt-1 {{ $errDetail ? '' : 'd-none' }}"
                                            style="max-width: 300px;"
                                            title="{{ $errDetail ?? '' }}"
                                            data-form-error="{{ $form->id }}">
                                            @if ($errDetail)
                                                <i class="bi bi-exclamation-circle"></i> {{ $errDetail }}
                                            @endif
                                        </div>
                                    </td>
                                    <td>
                                        <span class="ocr-badge {{ $badgeClass }}" data-form-status-badge="{{ $form->id }}">
                                            {{ $statusLabel === 'ocr.form_statuses.' . $effectiveStatus ? $effectiveStatus : $statusLabel }}
                                        </span>
                                    </td>
                                    <td>
                                        <div class="ocr-progress-wrap" title="{{ $progressTooltip }}">
                                            <div class="ocr-progress-track">
                                                <div class="ocr-progress-fill {{ $barStateClass }}"
                                                    data-form-progress-bar="{{ $form->id }}"
                                                    style="width: {{ $ocrPct }}%;"></div>
                                            </div>
                                            <span class="small {{ $form->status === 'error' ? 'text-danger fw-semibold' : 'text-muted' }} text-nowrap" data-form-progress-text="{{ $form->id }}">
                                                @if ($form->status === 'approved')
                                                    Xong
                                                @elseif ($form->status === 'error')
                                                    Lỗi OCR
                                                @elseif ($redCount > 0)
                                                    {{ $redCount }} đỏ
                                                @elseif ($yellowCount > 0)
                                                    {{ $yellowCount }} vàng
                                                @elseif ($isQueuedOcr)
                                                    Chờ lượt
                                                @elseif ($isProcessingOcr)
                                                    OCR {{ $ocrPct }}%{{ $ocrTotalPages > 1 && $ocrPagesDone > 0 ? " ({$ocrPagesDone}/{$ocrTotalPages})" : '' }}
                                                @elseif ($totalFields > 0 && $reviewedFields === 0)
                                                    0/{{ $totalFields }}
                                                @else
                                                    {{ $pct }}%
                                                @endif
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex align-items-center gap-1">
                                            @if ($enabledModels->isNotEmpty() && in_array($form->status, ['error', 'pending', 'processing'], true))
                                                <form action="{{ route('labeler.ocr.forms.retry', $form) }}" method="POST" class="m-0" data-form-retry-form="{{ $form->id }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-outline-warning btn-sm" title="Chạy OCR lại">
                                                        <i class="bi bi-arrow-clockwise"></i>
                                                    </button>
                                                </form>
                                            @endif
                                            <a href="{{ route('labeler.ocr.forms.show', $form) }}" class="btn btn-primary-gradient btn-sm">
                                                <i class="bi bi-layout-split"></i>
                                                <span>Đối soát</span>
                                            </a>
                                            <form action="{{ route('labeler.ocr.forms.destroy', $form) }}" method="POST" class="m-0"
                                                data-confirm="Xóa phiếu {{ $displayCode }} cùng toàn bộ ảnh và dữ liệu OCR?"
                                                onsubmit="return confirm(this.dataset.confirm);">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-danger btn-sm" title="Xóa phiếu này">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-2 d-block mb-2 opacity-50"></i>
                                        <div class="fw-semibold text-dark mb-1">Chưa có phiếu khảo sát nào</div>
                                        <div>Bấm vào khung bên phải hoặc kéo thả ảnh/PDF để tải lên và bắt đầu OCR.</div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($forms->hasPages())
                    <div class="pt-2">
                        {{ $forms->links() }}
                    </div>
                @endif

                <div class="ocr-legend">
                    <span><strong class="text-dark">Tiến độ</strong> = OCR trực tiếp / số trường đã sửa &amp; duyệt</span>
                    <span>·</span>
                    <span><strong class="text-dark">Vàng</strong> = OCR không chắc</span>
                    <span>·</span>
                    <span><strong class="text-dark">Đỏ</strong> = cần hỏi lại</span>
                    <span>·</span>
                    <span>Tích ô vuông đầu dòng để <strong>xóa nhiều phiếu</strong> cùng lúc</span>
                </div>
            </div>

            <!-- Cột phải: Thêm phiếu mới gọn gàng theo 2 bước -->
            <div class="ocr-shell-side">
                <div class="d-flex justify-content-between align-items-center">
                    <span class="ocr-section-kicker">Tải phiếu mới</span>
                    <span class="badge badge-soft-success">Tự cập nhật</span>
                </div>

                <div id="ocr-upload-feedback" class="d-none"></div>

                @if ($enabledModels->isEmpty())
                    <div class="alert alert-danger py-2 px-3 small mb-0" role="alert" id="ocr-upload-no-model-alert">
                        <div class="fw-semibold mb-1">
                            <i class="bi bi-exclamation-octagon-fill me-1"></i>Chưa có mô hình OCR nào đang bật
                        </div>
                        @if ($isAdmin ?? false)
                            <div>
                                Hệ thống chưa thể nhận dạng phiếu mới.
                                <a href="{{ route('labeler.ocr.models.index') }}" class="alert-link">Bật mô hình OCR &rarr;</a>
                            </div>
                        @else
                            <div>Hệ thống chưa thể nhận dạng phiếu mới. Vui lòng liên hệ quản trị viên để bật mô hình OCR.</div>
                        @endif
                    </div>
                @endif

                <div class="d-flex flex-column gap-2">
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label mb-0 small fw-semibold" for="ocr-upload-template">1. Loại phiếu</label>
                            @if ($isAdmin ?? false)
                                <a href="{{ route('labeler.ocr.templates.index') }}" class="small text-decoration-none">
                                    Tùy chỉnh mẫu <i class="bi bi-arrow-right-short"></i>
                                </a>
                            @endif
                        </div>
                        <select id="ocr-upload-template" class="form-select">
                            <option value="auto" {{ ($uploadDefaults['template_id'] ?? 'auto') === 'auto' ? 'selected' : '' }}>Tự nhận diện mẫu</option>
                            <option value="freeform" {{ ($uploadDefaults['template_id'] ?? 'auto') === 'freeform' ? 'selected' : '' }}>OCR tự do (không cần mẫu)</option>
                            @foreach ($templates as $tpl)
                                <option value="{{ $tpl->template_id }}" {{ ($uploadDefaults['template_id'] ?? 'auto') === $tpl->template_id ? 'selected' : '' }}>
                                    {{ strtoupper($tpl->template_id) }} · {{ $tpl->title }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label mb-1 small fw-semibold" for="ocr-upload-model">2. Mô hình OCR</label>
                        <select id="ocr-upload-model" class="form-select" @disabled($enabledModels->isEmpty())>
                            @if ($enabledModels->isEmpty())
                                <option value="">Chưa có mô hình OCR nào đang bật</option>
                            @else
                                <option value="" {{ ($uploadDefaults['model_id'] ?? null) === null ? 'selected' : '' }}>Mặc định theo mẫu</option>
                                @foreach ($enabledModels as $m)
                                    <option value="{{ $m->id }}" {{ (int) ($uploadDefaults['model_id'] ?? 0) === (int) $m->id ? 'selected' : '' }}>
                                        [{{ $m->kind === 'online' ? 'Online' : 'Local' }}] {{ $m->name }}
                                    </option>
                                @endforeach
                            @endif
                        </select>
                    </div>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pt-1">
                        <div class="d-flex align-items-center gap-1">
                            <button type="button" class="btn btn-outline-primary btn-sm" id="ocr-save-defaults-btn"
                                title="Lưu lựa chọn Loại phiếu & Mô hình OCR làm mặc định cho các lần sau">
                                <i class="bi bi-pin-angle"></i>
                                <span>Lưu mặc định</span>
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm {{ ! ($uploadDefaults['is_custom'] ?? false) ? 'd-none' : '' }}"
                                id="ocr-reset-defaults-btn" title="Đặt lại về Tự nhận diện & Mặc định theo mẫu">
                                Đặt lại
                            </button>
                        </div>
                        @if ($isAdmin ?? false)
                            <div class="form-check form-check-inline m-0" title="Áp dụng cấu hình mặc định này cho tất cả người dùng">
                                <input class="form-check-input" type="checkbox" id="ocr-defaults-global" checked>
                                <label class="form-check-label small text-muted" for="ocr-defaults-global">Mặc định chung</label>
                            </div>
                        @endif
                    </div>
                    <div id="ocr-defaults-status" class="small {{ ($uploadDefaults['is_custom'] ?? false) ? 'text-primary' : 'text-muted d-none' }}">
                        @if ($uploadDefaults['is_custom'] ?? false)
                            <i class="bi bi-check2-circle"></i> Đã áp dụng mặc định đã lưu
                        @endif
                    </div>
                </div>

                @if ($enabledModels->isNotEmpty())
                    <input type="file" id="ocr-file-input" class="d-none" multiple accept=".png,.jpg,.jpeg,.webp,.pdf,.md,.markdown,image/*,application/pdf,text/markdown">
                    <input type="file" id="ocr-camera-input" class="d-none" accept="image/*" capture="environment">

                    <div class="ocr-dropzone" id="ocr-dropzone" role="button" tabindex="0" aria-label="Kéo thả hoặc bấm để chọn tệp">
                        <i class="bi bi-cloud-arrow-up ocr-dropzone-icon"></i>
                        <div class="fw-semibold" style="font-size: 15px;">Bấm hoặc kéo thả ảnh / PDF / Markdown</div>
                        <div class="text-muted" style="font-size: 13px;">PNG, JPG, WEBP, PDF nhiều trang hoặc Markdown (.md)</div>
                        <div class="d-flex flex-wrap justify-content-center gap-2 mt-1">
                            <button type="button" class="btn btn-primary-gradient btn-sm" id="ocr-browse-btn">
                                <i class="bi bi-folder2-open"></i>
                                <span>Chọn tệp</span>
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="ocr-toggle-camera-btn">
                                <i class="bi bi-camera"></i>
                                <span>Chụp ảnh</span>
                            </button>
                        </div>
                    </div>

                    <div class="ocr-camera-box d-none" id="ocr-camera-preview">
                        <video id="ocr-camera-video" class="d-none w-100 h-100" style="object-fit: cover;" autoplay playsinline></video>
                        <div class="ocr-camera-paper"></div>
                        <div class="ocr-camera-corner tl"></div>
                        <div class="ocr-camera-corner tr"></div>
                        <div class="ocr-camera-corner bl"></div>
                        <div class="ocr-camera-corner br"></div>
                        <button type="button" class="btn btn-light btn-sm position-absolute" style="right: 12px; bottom: 10px; z-index: 3;" id="ocr-camera-snap-btn">
                            <i class="bi bi-camera-fill"></i>
                            <span>Chụp ngay</span>
                        </button>
                        <div class="ocr-camera-hint">Căn 4 góc phiếu vào khung rồi bấm Chụp ngay</div>
                    </div>
                @endif

                <div class="d-flex flex-column gap-2 mt-1">
                    <div class="ocr-section-kicker">Hàng đợi gần đây</div>
                    <div id="ocr-queue-list" class="d-flex flex-column gap-2">
                        @forelse ($recentJobs as $job)
                            @php
                                $link = $jobFormLinks[$job->id] ?? null;
                                $jLive = $jobLiveMeta[$job->id] ?? null;
                                $isJobProcessing = $job->status === 'processing';
                                $isJobQueued = $job->status === 'queued';
                                $jPct = $isJobProcessing ? max(5, (int) ($jLive['progress'] ?? $job->progress)) : (int) $job->progress;
                                $jStage = $isJobProcessing
                                    ? (string) ($jLive['stage'] ?? 'Đang xử lý OCR...')
                                    : ($isJobQueued ? 'Đang chờ hàng đợi...' : null);
                            @endphp
                            <div class="ocr-file-item {{ $job->status === 'failed' ? 'is-warn' : '' }}">
                                <div class="min-w-0 flex-grow-1">
                                    <div class="d-flex align-items-center justify-content-between gap-2">
                                        @if ($link)
                                            <a href="{{ $link['url'] }}" class="fw-semibold text-primary text-decoration-none text-truncate" style="max-width: 170px;">
                                                {{ $link['label'] }}
                                            </a>
                                        @else
                                            <span class="mono fw-semibold">Tác vụ #{{ $job->id }}</span>
                                        @endif
                                        <span class="small text-muted text-nowrap">
                                            @if ($job->status === 'failed')
                                                <span class="text-danger fw-semibold">Lỗi</span>
                                            @elseif ($job->status === 'completed')
                                                <span class="text-success">Xong</span>
                                            @elseif ($isJobQueued)
                                                <span>Chờ</span>
                                            @else
                                                {{ $jPct }}%
                                            @endif
                                        </span>
                                    </div>
                                    @if ($isJobProcessing)
                                        <div class="ocr-queue-progress" title="{{ $jStage }}">
                                            <div style="width: {{ $jPct }}%;"></div>
                                        </div>
                                        @if ($jStage)
                                            <div class="small text-muted text-truncate mt-1" style="font-size: 11px;">{{ $jStage }}</div>
                                        @endif
                                    @elseif ($isJobQueued)
                                        <div class="small text-muted text-truncate mt-1" style="font-size: 11px;">{{ $jStage }}</div>
                                    @endif
                                    @if ($job->status === 'failed' && $job->error)
                                        <div class="small text-danger text-truncate" title="{{ $job->error }}">{{ $job->error }}</div>
                                    @endif
                                </div>
                                <form action="{{ route('labeler.ocr.jobs.destroy', $job) }}" method="POST" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-link btn-sm text-muted p-1" style="min-height: 28px;" title="Xóa khỏi hàng đợi">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </form>
                            </div>
                        @empty
                            <div class="ocr-file-item">
                                <span class="text-muted small">Hàng đợi đang trống</span>
                                <span class="small text-success">Sẵn sàng</span>
                            </div>
                        @endforelse
                        @if (($hiddenQueuedCount ?? 0) > 0)
                            <div class="small text-muted text-center py-1">
                                + {{ $hiddenQueuedCount }} tác vụ khác đang chờ trong hàng đợi
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/ocr/upload.js') }}"></script>
@endpush
