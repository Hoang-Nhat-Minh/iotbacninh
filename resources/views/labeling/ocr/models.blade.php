@extends('layouts.labeler')

@section('title', 'Quản Lý Mô Hình OCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}?v={{ @filemtime(public_path('css/ocr.css')) ?: 1 }}">
@endpush

@section('content')
    @php
        $svcHealth = $serviceHealth ?? [
            'ok' => $serviceHealthy,
            'base_url' => (string) config('services.ocr.base_url', 'http://127.0.0.1:9060'),
            'latency_ms' => null,
            'detail' => null,
            'error' => null,
        ];
        $showKindFilter = ($kindCounts['all'] ?? 0) > 5 || $kind !== '';
        $hasEnvLlamaKey = trim((string) config('services.ocr.llama_cloud_api_key', '')) !== '';
    @endphp

    <div class="ocr-page"
        id="ocr-models-page"
        data-store-url="{{ route('labeler.ocr.models.store') }}"
        data-update-template="{{ route('labeler.ocr.models.update', ['model' => '__ID__']) }}"
        data-test-template="{{ route('labeler.ocr.models.test', ['model' => '__ID__']) }}"
        data-health-url="{{ route('labeler.ocr.models.health') }}"
        data-verify-url="{{ route('labeler.ocr.models.verify') }}"
        data-csrf="{{ csrf_token() }}">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-cpu-fill text-primary me-2"></i>
                    Mô Hình OCR
                </h4>
                <p class="page-subtitle">
                    Quản lý API key và bật/tắt mô hình nhận dạng chữ viết tay (Local &amp; Online).
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button"
                    id="ocr-btn-check-health"
                    class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }} border-0"
                    style="cursor: pointer;"
                    title="{{ $serviceHealthy ? ('Kết nối OK (' . ($svcHealth['base_url'] ?? '') . ') - Bấm để kiểm tra lại') : (($svcHealth['error'] ?? 'Chưa kết nối dịch vụ OCR') . ' - Bấm để kiểm tra lại') }}">
                    <span class="ocr-dot"></span>
                    <span id="ocr-health-pill-text">{{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}</span>
                    <i class="bi bi-arrow-repeat ms-1 small"></i>
                </button>

                <button type="button" class="btn btn-primary-gradient" id="ocr-btn-add-model">
                    <i class="bi bi-plus-lg"></i>
                    <span>Thêm mô hình</span>
                </button>
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div id="ocr-health-banner" class="alert {{ $serviceHealthy ? 'd-none' : 'alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2' }} mb-3" role="alert">
            @if (! $serviceHealthy)
                <div>
                    <strong><i class="bi bi-exclamation-triangle-fill me-1"></i>Dịch vụ OCR nội bộ chưa kết nối:</strong>
                    <span class="small">Máy chủ web Laravel không gọi được <code>{{ $svcHealth['base_url'] }}</code> ({{ $svcHealth['error'] ?? 'Không thể kết nối' }}). Đây là kết nối giữa Laravel và <code>ocr_service</code>, <strong>không phải</strong> lỗi sai API key của bạn.</span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-dark ocr-trigger-health-check">
                    <i class="bi bi-arrow-repeat"></i> Kiểm tra lại kết nối
                </button>
            @endif
        </div>

        @if (($enabledModelsCount ?? 0) === 0)
            <div class="alert alert-danger d-flex flex-wrap align-items-center gap-2 mb-3" role="alert" id="ocr-no-active-model-alert">
                <i class="bi bi-exclamation-octagon-fill fs-5"></i>
                <div>
                    @if (($kindCounts['all'] ?? 0) === 0)
                        <strong>Chưa có mô hình OCR nào trong hệ thống.</strong>
                        Hãy bấm <strong>+ Thêm mô hình</strong> để cấu hình và bật ít nhất 1 mô hình trước khi tải phiếu lên.
                    @else
                        <strong>Hiện chưa có mô hình OCR nào đang bật.</strong>
                        Hệ thống sẽ không thể xử lý phiếu tải lên hoặc OCR lại cho đến khi bạn bật ít nhất 1 mô hình bên dưới.
                    @endif
                </div>
            </div>
        @endif

        <div class="ocr-shell p-4 d-flex flex-column gap-3 mb-3">
            @if ($showKindFilter)
                <div class="ocr-chip-row">
                    <a href="{{ route('labeler.ocr.models.index') }}"
                        class="ocr-chip {{ $kind === '' ? 'is-active' : '' }}">
                        <span>Tất cả</span>
                        <span class="ocr-chip-count">({{ $kindCounts['all'] ?? 0 }})</span>
                    </a>
                    <a href="{{ route('labeler.ocr.models.index', ['kind' => 'local']) }}"
                        class="ocr-chip {{ $kind === 'local' ? 'is-active' : '' }}">
                        <span>Local</span>
                        <span class="ocr-chip-count">({{ $kindCounts['local'] ?? 0 }})</span>
                    </a>
                    <a href="{{ route('labeler.ocr.models.index', ['kind' => 'online']) }}"
                        class="ocr-chip {{ $kind === 'online' ? 'is-active' : '' }}">
                        <span>Online</span>
                        <span class="ocr-chip-count">({{ $kindCounts['online'] ?? 0 }})</span>
                    </a>
                </div>
            @endif

            <div class="table-responsive">
                <table class="ocr-table">
                    <thead>
                        <tr>
                            <th>Mô hình</th>
                            <th style="width: 190px;">API Key</th>
                            <th style="width: 245px;">Trạng thái</th>
                            <th class="text-end" style="width: 190px;">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($models as $model)
                            @php
                                $usage = $todayUsage->get($model->id);
                                $cfg = $model->config ?? [];
                                $modelTag = $cfg['model'] ?? ($cfg['model_id'] ?? (! empty($cfg['tier']) ? 'tier: ' . $cfg['tier'] : null));
                                $metaParts = array_values(array_filter([
                                    $modelTag,
                                    $model->provider,
                                    ($model->kind === 'local' && ! empty($cfg['endpoint'])) ? $cfg['endpoint'] : null,
                                    (($usage?->calls ?? 0) > 0) ? (($usage->calls) . ' lượt hôm nay') : null,
                                ]));
                                $modelPayload = [
                                    'id' => $model->id,
                                    'name' => $model->name,
                                    'kind' => $model->kind,
                                    'provider' => $model->provider,
                                    'endpoint' => $cfg['endpoint'] ?? '',
                                    'model_name' => $cfg['model'] ?? ($cfg['model_id'] ?? ($cfg['tier'] ?? '')),
                                    'temperature' => $cfg['temperature'] ?? 0.0,
                                    'system_prompt' => $cfg['system_prompt'] ?? '',
                                    'language' => $cfg['language'] ?? 'vi',
                                    'result_type' => $cfg['result_type'] ?? 'markdown',
                                    'enabled' => $model->enabled,
                                    'fallback_model_id' => $model->fallback_model_id,
                                    'rate_limit_per_min' => $model->rate_limit_per_min,
                                    'masked_secret' => $model->masked_secret,
                                ];
                            @endphp
                            <tr>
                                <td>
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="fw-semibold">{{ $model->name }}</span>
                                        @if ($model->kind === 'online')
                                            <span class="ocr-badge ocr-badge-online">
                                                <i class="bi bi-cloud-arrow-up"></i>Online
                                            </span>
                                        @else
                                            <span class="ocr-badge ocr-badge-local">
                                                <i class="bi bi-hdd-rack"></i>Local
                                            </span>
                                        @endif
                                    </div>
                                    <div class="small text-muted mono mt-1 text-truncate"
                                        style="max-width: 420px;"
                                        title="{{ $cfg['endpoint'] ?? implode(' · ', $metaParts) }}">
                                        {{ implode(' · ', $metaParts) }}
                                    </div>
                                </td>
                                <td>
                                    @php
                                        $hasEffectiveKey = (bool) $model->masked_secret
                                            || ($model->provider === 'llamaparse' && $hasEnvLlamaKey);
                                        $autoVerifyLocal = $model->enabled && $model->kind === 'local';
                                        $missingOnlineKey = $model->enabled && $model->kind === 'online' && ! $hasEffectiveKey;
                                    @endphp
                                    @if ($model->masked_secret)
                                        <span class="mono text-body">{{ $model->masked_secret }}</span>
                                    @elseif ($model->provider === 'llamaparse' && $hasEnvLlamaKey)
                                        <span class="small fw-semibold text-success mono">ENV: LLAMA_CLOUD_API_KEY</span>
                                    @elseif ($model->kind === 'local')
                                        <span class="small text-muted">Không cần</span>
                                    @else
                                        <span class="ocr-badge ocr-badge-needs_review">Chưa có key</span>
                                    @endif
                                </td>
                                <td>
                                    <form action="{{ route('labeler.ocr.models.update', $model) }}" method="POST" class="m-0">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="toggle_enabled" value="1">
                                        <div class="form-check form-switch m-0 d-inline-flex align-items-center gap-2">
                                            <input class="form-check-input ocr-model-switch {{ $autoVerifyLocal ? 'is-checking' : '' }} {{ $missingOnlineKey ? 'is-error' : '' }}"
                                                type="checkbox"
                                                role="switch"
                                                id="ocr-model-switch-{{ $model->id }}"
                                                data-model-id="{{ $model->id }}"
                                                data-model-kind="{{ $model->kind }}"
                                                data-auto-verify="{{ $autoVerifyLocal ? '1' : '0' }}"
                                                aria-label="{{ $model->enabled ? 'Tắt' : 'Bật' }} mô hình {{ $model->name }}"
                                                @checked($model->enabled)>
                                            <label class="form-check-label small fw-semibold {{ $missingOnlineKey ? 'text-danger' : (($model->enabled && ! $autoVerifyLocal) ? 'text-success' : 'text-muted') }}"
                                                for="ocr-model-switch-{{ $model->id }}"
                                                data-status-label="{{ $model->id }}"
                                                style="cursor: pointer;">
                                                @if ($missingOnlineKey)
                                                    Lỗi: Thiếu key
                                                @elseif ($autoVerifyLocal)
                                                    Đang kiểm tra...
                                                @else
                                                    {{ $model->enabled ? 'Đang bật' : 'Đang tắt' }}
                                                @endif
                                            </label>
                                        </div>
                                    </form>
                                    <div class="small mt-1 ocr-verify-badge {{ ($autoVerifyLocal || $missingOnlineKey) ? ($missingOnlineKey ? 'text-danger' : 'text-muted') : 'd-none' }}"
                                        style="max-width: 240px; line-height: 1.35;"
                                        data-verify-badge="{{ $model->id }}">
                                        @if ($missingOnlineKey)
                                            ✗ Chưa thiết lập API key
                                        @elseif ($autoVerifyLocal)
                                            Đang kiểm tra kết nối...
                                        @endif
                                    </div>
                                </td>
                                <td class="text-end text-nowrap">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-1">
                                        <button type="button" class="btn btn-outline-primary btn-sm ocr-btn-edit-model"
                                            data-model='@json($modelPayload)'>
                                            <i class="bi bi-pencil"></i> Sửa
                                        </button>

                                        <button type="button" class="btn btn-outline-secondary btn-sm ocr-btn-test-model"
                                            data-model-id="{{ $model->id }}"
                                            data-model-name="{{ $model->name }}">
                                            <i class="bi bi-play-fill"></i> Thử
                                        </button>

                                        <div class="dropdown d-inline-block">
                                            <button type="button"
                                                class="btn btn-outline-secondary btn-sm px-2"
                                                data-bs-toggle="dropdown"
                                                data-bs-popper-config='{"strategy":"fixed"}'
                                                aria-expanded="false"
                                                title="Thêm thao tác">
                                                <i class="bi bi-three-dots"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                                <li>
                                                    <button type="button"
                                                        class="dropdown-item ocr-btn-verify-row"
                                                        data-model-id="{{ $model->id }}"
                                                        data-model-name="{{ $model->name }}">
                                                        <i class="bi bi-plug text-info me-2"></i>Kiểm tra kết nối
                                                    </button>
                                                </li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <form action="{{ route('labeler.ocr.models.destroy', $model) }}"
                                                        method="POST"
                                                        class="m-0 ocr-delete-model-form"
                                                        data-confirm="Xóa mô hình {{ $model->name }}?">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="dropdown-item text-danger">
                                                            <i class="bi bi-trash me-2"></i>Xóa mô hình
                                                        </button>
                                                    </form>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center py-5 text-muted">
                                    <i class="bi bi-cpu fs-2 d-block mb-2 opacity-50"></i>
                                    <div class="fw-semibold text-dark mb-1">Chưa có mô hình OCR nào được khởi tạo</div>
                                    <div>Bấm <strong>Thêm mô hình</strong> hoặc chạy <code>php artisan db:seed --class=OcrModelSeeder</code>.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="ocr-models-footer-strip">
            <span>Muốn gán mô hình mặc định cho từng loại phiếu (B1–B4, DS5/DS6, Tự do)?</span>
            <a href="{{ route('labeler.ocr.templates.index') }}" class="btn btn-outline-secondary btn-sm">
                <span>Cấu hình tại Mẫu phiếu</span>
                <i class="bi bi-arrow-right"></i>
            </a>
        </div>
    </div>

    <!-- Modal Thêm / Sửa Mô Hình -->
    <div class="modal fade" id="ocrModelFormModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <form id="ocr-model-form" method="POST" action="{{ route('labeler.ocr.models.store') }}" class="modal-content">
                @csrf
                <input type="hidden" id="ocr-mf-method" name="_method" value="POST" disabled>

                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="ocr-mf-title">Thêm Mô Hình OCR</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>

                <div class="modal-body d-flex flex-column gap-3">
                    <div class="p-2 px-3 rounded-3 bg-light border d-flex flex-wrap align-items-center gap-2">
                        <span class="small fw-semibold text-muted me-1">Điền nhanh:</span>
                        <button type="button" class="btn btn-outline-primary btn-sm ocr-preset-btn" data-preset="llamaparse_agentic">LlamaParse (Agentic)</button>
                        <button type="button" class="btn btn-outline-primary btn-sm ocr-preset-btn" data-preset="gemini38">Gemini 3.8 Flash</button>
                        <button type="button" class="btn btn-outline-success btn-sm ocr-preset-btn" data-preset="paddleocr_vl">PaddleOCR-VL (Local OpenAI)</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm ocr-preset-btn" data-preset="local_vlm">LLM OCR (Ollama / vLLM)</button>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="ocr-mf-name">Tên hiển thị <span class="text-danger">*</span></label>
                            <input type="text" id="ocr-mf-name" name="name" class="form-control" required maxlength="150"
                                placeholder="Ví dụ: Gemini 3.8 Flash (Online)">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="ocr-mf-kind">Nhóm <span class="text-danger">*</span></label>
                            <select id="ocr-mf-kind" name="kind" class="form-select" required>
                                <option value="online">Online (API ngoài)</option>
                                <option value="local">Local (Nội bộ)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="ocr-mf-provider">Provider <span class="text-danger">*</span></label>
                            <select id="ocr-mf-provider" name="provider" class="form-select" required>
                                <option value="llamaparse">llamaparse (LlamaParse Online)</option>
                                <option value="openai_compatible">openai_compatible (Gemini / OpenAI)</option>
                                <option value="local_openai">local_openai (PaddleOCR / LLM OCR)</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3" id="ocr-mf-endpoint-group">
                        <div class="col-md-7">
                            <label class="form-label" for="ocr-mf-endpoint">Endpoint URL</label>
                            <input type="text" id="ocr-mf-endpoint" name="endpoint" class="form-control mono"
                                placeholder="https://generativelanguage.googleapis.com/v1beta/openai">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="ocr-mf-model-name" id="ocr-mf-model-label">Mã Model</label>
                            <input type="text" id="ocr-mf-model-name" name="model_name" class="form-control mono"
                                placeholder="gemini-3.8-flash">
                        </div>
                    </div>

                    <div class="row g-3 d-none" id="ocr-mf-llama-group">
                        <div class="col-md-6">
                            <label class="form-label" for="ocr-mf-language">Ngôn ngữ OCR (LlamaParse)</label>
                            <input type="text" id="ocr-mf-language" name="language" class="form-control mono" value="vi" placeholder="vi">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="ocr-mf-result-type">Định dạng kết quả</label>
                            <select id="ocr-mf-result-type" name="result_type" class="form-select">
                                <option value="markdown">Markdown (giữ cấu trúc bảng/đoạn)</option>
                                <option value="text">Plain Text (văn bản thuần)</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3" id="ocr-mf-prompt-group">
                        <div class="col-md-9" id="ocr-mf-prompt-col">
                            <label class="form-label" for="ocr-mf-prompt" id="ocr-mf-prompt-label">System Prompt (VLM)</label>
                            <textarea id="ocr-mf-prompt" name="system_prompt" rows="2" class="form-control">Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.</textarea>
                        </div>
                        <div class="col-md-3" id="ocr-mf-temp-col">
                            <label class="form-label" for="ocr-mf-temp">Temperature</label>
                            <input type="number" step="0.1" min="0" max="2" id="ocr-mf-temp" name="temperature" class="form-control" value="0">
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="ocr-mf-secret">API Key</label>
                            <input type="password" id="ocr-mf-secret" name="secret" class="form-control mono" autocomplete="new-password"
                                placeholder="Dán API key vào đây">
                            <div class="form-text" id="ocr-mf-secret-hint">Mã hoá trong DB bằng <code>APP_KEY</code> và chỉ hiện 4 ký tự cuối. Để trống nếu dùng mô hình Local hoặc giữ nguyên key đã lưu.</div>
                            <div class="form-check mt-1 d-none" id="ocr-mf-clear-secret-wrap">
                                <input class="form-check-input" type="checkbox" id="ocr-mf-clear-secret" name="clear_secret" value="1">
                                <label class="form-check-label small text-danger" for="ocr-mf-clear-secret">Xóa API key hiện tại</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="ocr-mf-rate">Giới hạn (req/phút)</label>
                            <input type="number" min="1" max="10000" id="ocr-mf-rate" name="rate_limit_per_min" class="form-control" placeholder="30">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="ocr-mf-fallback">Mô hình dự phòng</label>
                            <select id="ocr-mf-fallback" name="fallback_model_id" class="form-select">
                                <option value="">-- Không --</option>
                                @foreach ($localModels as $lm)
                                    <option value="{{ $lm->id }}">{{ $lm->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="ocr-mf-enabled" name="enabled" value="1" checked>
                        <label class="form-check-label fw-semibold" for="ocr-mf-enabled">Bật mô hình này ngay</label>
                    </div>

                    <div id="ocr-mf-verify-result" class="d-none"></div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-info me-auto" id="ocr-mf-verify-btn">
                        <i class="bi bi-plug"></i>
                        <span>Kiểm tra kết nối &amp; API Key</span>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Hủy</button>
                    <button type="submit" class="btn btn-primary-gradient">
                        <i class="bi bi-check-lg"></i>
                        <span>Lưu cấu hình</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Thử Nghiệm Mô Hình -->
    <div class="modal fade" id="ocrModelTestModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Thử Nghiệm OCR: <span id="ocr-tm-name" class="text-primary"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>
                <form id="ocr-test-model-form" class="modal-body d-flex flex-column gap-3">
                    <div id="ocr-tm-offline-warn" class="alert alert-warning py-2 small mb-0 {{ $serviceHealthy ? 'd-none' : '' }}">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        Dịch vụ OCR nội bộ đang ngoại tuyến (<code>{{ $svcHealth['base_url'] }}</code>). Hãy kiểm tra kết nối trước khi gửi ảnh thử.
                    </div>
                    <div>
                        <label class="form-label" for="ocr-tm-file">Chọn 1 ảnh vùng chữ viết tay (PNG, JPG, WEBP)</label>
                        <input type="file" id="ocr-tm-file" accept=".png,.jpg,.jpeg,.webp,image/*" class="form-control" required>
                    </div>
                    <div id="ocr-tm-verify-result" class="d-none"></div>
                    <div id="ocr-tm-result" class="d-none p-3 rounded-3 border bg-light"></div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <button type="button" class="btn btn-outline-info btn-sm" id="ocr-tm-verify-btn">
                            <i class="bi bi-plug"></i>
                            <span>Kiểm tra kết nối &amp; API Key (không cần ảnh)</span>
                        </button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Đóng</button>
                            <button type="submit" class="btn btn-primary-gradient" id="ocr-tm-submit">
                                <i class="bi bi-play-fill"></i>
                                <span>Chạy thử OCR</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/ocr/models.js') }}?v={{ @filemtime(public_path('js/ocr/models.js')) ?: 1 }}"></script>
@endpush
