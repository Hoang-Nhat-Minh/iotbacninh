@extends('layouts.labeler')

@section('title', 'Quản Lý Mô Hình OCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    @php
        $geminiModel = $allModelsList->first(fn ($m) => str_contains(strtolower($m->name), 'gemini-3.8') || str_contains(strtolower((string) ($m->config['model'] ?? '')), 'gemini-3.8') || str_contains(strtolower($m->name), 'gemini'));
        $llamaModel = $allModelsList->first(fn ($m) => $m->provider === 'llamaparse' || str_contains(strtolower($m->name), 'llamaparse'));
        $svcHealth = $serviceHealth ?? [
            'ok' => $serviceHealthy,
            'base_url' => (string) config('services.ocr.base_url', 'http://127.0.0.1:9060'),
            'latency_ms' => null,
            'detail' => null,
            'error' => null,
        ];
    @endphp

    <div class="ocr-page">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-cpu-fill text-primary me-2"></i>
                    Mô Hình OCR (Chỉ Quản Trị Viên)
                </h4>
                <p class="page-subtitle">
                    Cấu hình các mô hình nhận dạng chữ viết tay chạy nội bộ (Local) và qua API bên ngoài (Online).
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

                <form action="{{ route('labeler.ocr.models.toggle_online') }}" method="POST" class="m-0">
                    @csrf
                    <input type="hidden" name="allow" value="{{ $allowOnline ? '0' : '1' }}">
                    <button type="submit" class="btn {{ $allowOnline ? 'btn-success-gradient' : 'btn-outline-secondary' }}">
                        <i class="bi bi-globe2"></i>
                        <span>Mô hình Online: {{ $allowOnline ? 'Đang bật (Bấm để tắt)' : 'Đang tắt (Bấm để bật)' }}</span>
                    </button>
                </form>

                <button type="button" class="btn btn-outline-primary" id="ocr-btn-quick-gemini">
                    <i class="bi bi-stars"></i>
                    <span>Gemini 3.8</span>
                </button>

                <button type="button" class="btn btn-outline-primary" id="ocr-btn-quick-llama">
                    <i class="bi bi-file-earmark-code"></i>
                    <span>LlamaParse</span>
                </button>

                <button type="button" class="btn btn-outline-secondary" id="ocr-btn-compare-models">
                    <i class="bi bi-layout-split"></i>
                    <span>So sánh mô hình</span>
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

        <div class="alert alert-info d-flex align-items-center gap-2 mb-4" role="alert">
            <i class="bi bi-shield-lock-fill fs-5"></i>
            <div>
                API key được mã hoá trong cơ sở dữ liệu bằng <code>APP_KEY</code> và chỉ hiện 4 ký tự cuối. Mô hình Online (Gemini 3.8 Flash, LlamaParse) sẽ đọc đầy đủ toàn bộ các trường chữ viết tay trên trang phiếu.
            </div>
        </div>

        <div class="ocr-shell p-4 d-flex flex-column gap-3 mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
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

                <span class="small text-muted">Hỗ trợ so sánh trực tiếp <strong>Gemini 3.8 Flash</strong> (<code>openai_compatible</code>) và <strong>LlamaParse</strong> (<code>llamaparse</code>) cùng ảnh đầu vào.</span>
            </div>

            <div class="table-responsive">
                <table class="ocr-table">
                    <thead>
                        <tr>
                            <th>Tên mô hình</th>
                            <th>Nhóm</th>
                            <th>Provider · Model ID</th>
                            <th>API Key</th>
                            <th>Giới hạn · Dự phòng</th>
                            <th class="text-center">Hôm nay</th>
                            <th>Trạng thái</th>
                            <th class="text-end" style="width: 310px;">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($models as $model)
                            @php
                                $usage = $todayUsage->get($model->id);
                                $cfg = $model->config ?? [];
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
                                    <div class="fw-semibold">{{ $model->name }}</div>
                                    @if (! empty($cfg['endpoint']))
                                        <div class="small text-muted text-truncate" style="max-width: 240px;">{{ $cfg['endpoint'] }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($model->kind === 'online')
                                        <span class="ocr-badge ocr-badge-online">
                                            <i class="bi bi-cloud-arrow-up"></i>Online
                                        </span>
                                    @else
                                        <span class="ocr-badge ocr-badge-local">
                                            <i class="bi bi-hdd-rack"></i>Local
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    <div class="mono">{{ $model->provider }}</div>
                                    @if (! empty($cfg['model']) || ! empty($cfg['model_id']) || ! empty($cfg['tier']))
                                        <div class="small text-muted mono">{{ $cfg['model'] ?? ($cfg['model_id'] ?? ('tier: ' . $cfg['tier'])) }}</div>
                                    @endif
                                </td>
                                <td class="mono text-muted">
                                    @if ($model->masked_secret)
                                        {{ $model->masked_secret }}
                                    @elseif ($model->provider === 'llamaparse' && trim((string) config('services.ocr.llama_cloud_api_key', '')) !== '')
                                        <span class="text-success">ENV: LLAMA_CLOUD_API_KEY</span>
                                    @else
                                        Chưa thiết lập
                                    @endif
                                    <div class="small mt-1 ocr-verify-badge d-none" style="font-family: inherit;" data-verify-badge="{{ $model->id }}"></div>
                                </td>
                                <td>
                                    <div>{{ $model->rate_limit_per_min ? $model->rate_limit_per_min . ' req/phút' : 'Không giới hạn' }}</div>
                                    @if ($model->fallbackModel)
                                        <div class="small text-muted">Dự phòng: {{ $model->fallbackModel->name }}</div>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <span class="ocr-badge ocr-badge-ready">{{ $usage?->calls ?? 0 }} lượt / {{ $usage?->images ?? 0 }} ảnh</span>
                                </td>
                                <td>
                                    @if ($model->enabled)
                                        <span class="ocr-badge ocr-badge-approved">Đang bật</span>
                                    @else
                                        <span class="ocr-badge ocr-badge-pending">Đang tắt</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <button type="button" class="btn btn-outline-primary btn-sm ocr-btn-edit-model"
                                            data-model='@json($modelPayload)'>
                                            <i class="bi bi-pencil"></i> Sửa
                                        </button>

                                        <button type="button" class="btn btn-outline-info btn-sm ocr-btn-verify-row"
                                            data-model-id="{{ $model->id }}"
                                            data-model-name="{{ $model->name }}"
                                            title="Kiểm tra kết nối & API key (không tốn credit)">
                                            <i class="bi bi-plug"></i> Kiểm tra
                                        </button>

                                        <button type="button" class="btn btn-outline-secondary btn-sm ocr-btn-test-model"
                                            data-model-id="{{ $model->id }}"
                                            data-model-name="{{ $model->name }}">
                                            <i class="bi bi-play-fill"></i> Thử
                                        </button>

                                        <form action="{{ route('labeler.ocr.models.update', $model) }}" method="POST" class="m-0">
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="toggle_enabled" value="1">
                                            <button type="submit" class="btn btn-sm {{ $model->enabled ? 'btn-outline-warning' : 'btn-outline-success' }}"
                                                title="{{ $model->enabled ? 'Tắt mô hình' : 'Bật mô hình' }}">
                                                {{ $model->enabled ? 'Tắt' : 'Bật' }}
                                            </button>
                                        </form>

                                        <form action="{{ route('labeler.ocr.models.destroy', $model) }}" method="POST" class="m-0"
                                            data-confirm="Xóa mô hình {{ $model->name }}?"
                                            onsubmit="return confirm(this.dataset.confirm);">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm" title="Xóa">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="text-center py-5 text-muted">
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

        <!-- Cấu hình mô hình mặc định theo mẫu phiếu & kiểu trường -->
        @if ($kind === '' && $templates->isNotEmpty())
            <div class="ocr-shell p-4">
                <form action="{{ route('labeler.ocr.models.defaults') }}" method="POST" class="d-flex flex-column gap-3">
                    @csrf
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h5 class="fw-bold mb-1">Mô Hình Mặc Định Theo Mẫu Phiếu</h5>
                            <div class="small text-muted">Áp dụng khi tải lên ở chế độ "Mặc định theo mẫu".</div>
                        </div>
                        <button type="submit" class="btn btn-primary-gradient">
                            <i class="bi bi-save"></i>
                            <span>Lưu mặc định</span>
                        </button>
                    </div>

                    <div class="table-responsive">
                        <table class="ocr-table">
                            <thead>
                                <tr>
                                    <th>Mẫu phiếu</th>
                                    <th>Dòng ngắn (<code>text_line</code>)</th>
                                    <th>Đoạn văn nhiều dòng (<code>text_block</code>)</th>
                                    <th>Số / Phần trăm / Tiền (<code>number</code>)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <span class="mono fw-semibold text-primary">FREEFORM</span>
                                        <div class="small text-muted">OCR tự do (không theo mẫu)</div>
                                    </td>
                                    @foreach (['text_line', 'text_block', 'number'] as $ftype)
                                        @php
                                            $selectedId = $defaults->get('freeform:' . $ftype)?->model_id;
                                        @endphp
                                        <td>
                                            <select name="defaults[freeform][{{ $ftype }}]" class="form-select form-select-sm">
                                                <option value="">-- Tự chọn Local mặc định --</option>
                                                @foreach ($allModelsList as $optModel)
                                                    <option value="{{ $optModel->id }}" {{ (int) $selectedId === (int) $optModel->id ? 'selected' : '' }}>
                                                        [{{ $optModel->kind === 'online' ? 'Online' : 'Local' }}] {{ $optModel->name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </td>
                                    @endforeach
                                </tr>
                                @foreach ($templates as $tpl)
                                    <tr>
                                        <td>
                                            <span class="mono fw-semibold text-primary">{{ strtoupper($tpl->template_id) }}</span>
                                            <div class="small text-muted">{{ $tpl->title }}</div>
                                        </td>
                                        @foreach (['text_line', 'text_block', 'number'] as $ftype)
                                            @php
                                                $selectedId = $defaults->get($tpl->template_id . ':' . $ftype)?->model_id;
                                            @endphp
                                            <td>
                                                <select name="defaults[{{ $tpl->template_id }}][{{ $ftype }}]" class="form-select form-select-sm">
                                                    <option value="">-- Tự chọn Local mặc định --</option>
                                                    @foreach ($allModelsList as $optModel)
                                                        <option value="{{ $optModel->id }}" {{ (int) $selectedId === (int) $optModel->id ? 'selected' : '' }}>
                                                            [{{ $optModel->kind === 'online' ? 'Online' : 'Local' }}] {{ $optModel->name }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </form>
            </div>
        @endif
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
                                placeholder="Dán API key vào đây (mã hoá trong DB)">
                            <div class="form-text" id="ocr-mf-secret-hint">Để trống nếu dùng mô hình Local hoặc giữ nguyên key đã lưu.</div>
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

    <!-- Modal So Sánh Nhiều Mô Hình Song Song -->
    <div class="modal fade" id="ocrCompareModelsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">
                        <i class="bi bi-layout-split text-primary me-2"></i>
                        So Sánh Các Mô Hình OCR Trên Cùng 1 Ảnh
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>
                <form id="ocr-compare-form" class="modal-body d-flex flex-column gap-3">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label" for="ocr-cmp-file">Chọn 1 ảnh phiếu / vùng chữ viết tay (PNG, JPG, WEBP)</label>
                            <input type="file" id="ocr-cmp-file" accept=".png,.jpg,.jpeg,.webp,image/*" class="form-control" required>
                        </div>
                        <div class="col-md-6 d-flex justify-content-md-end gap-2">
                            <button type="submit" class="btn btn-primary-gradient" id="ocr-cmp-submit">
                                <i class="bi bi-play-fill"></i>
                                <span>Chạy so sánh song song</span>
                            </button>
                        </div>
                    </div>

                    <div>
                        <div class="form-label mb-2">Chọn các mô hình muốn so sánh (ví dụ: Gemini 3.8 Flash &amp; LlamaParse):</div>
                        <div class="d-flex flex-wrap gap-2" id="ocr-cmp-model-list">
                            @foreach ($models as $m)
                                @php
                                    $autoChecked = $m->enabled && in_array($m->provider, ['openai_compatible', 'llamaparse', 'local_openai'], true);
                                @endphp
                                <label class="ocr-choice-pill mb-0" style="cursor: pointer;">
                                    <input type="checkbox" class="form-check-input mt-0 ocr-cmp-model-cb"
                                        value="{{ $m->id }}"
                                        data-name="{{ $m->name }}"
                                        data-provider="{{ $m->provider }}"
                                        data-kind="{{ $m->kind }}"
                                        {{ $autoChecked ? 'checked' : '' }}>
                                    <span>[{{ $m->kind === 'online' ? 'Online' : 'Local' }}] {{ $m->name }}</span>
                                    @if ($m->kind === 'online' && empty($m->masked_secret))
                                        <span class="small text-danger">(chưa có key)</span>
                                    @endif
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div id="ocr-cmp-results" class="row g-3 d-none"></div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const storeUrl = @json(route('labeler.ocr.models.store'));
            const updateTpl = @json(route('labeler.ocr.models.update', ['model' => '__ID__']));
            const testTpl = @json(route('labeler.ocr.models.test', ['model' => '__ID__']));
            const healthUrl = @json(route('labeler.ocr.models.health'));
            const verifyUrl = @json(route('labeler.ocr.models.verify'));
            const csrfToken = @json(csrf_token());
            const geminiExisting = @json($geminiModel ? $geminiModel->id : null);
            const llamaExisting = @json($llamaModel ? $llamaModel->id : null);
            let editingModelId = null;

            const healthPillBtn = document.getElementById('ocr-btn-check-health');
            const healthPillText = document.getElementById('ocr-health-pill-text');
            const healthBannerEl = document.getElementById('ocr-health-banner');
            const tmOfflineWarn = document.getElementById('ocr-tm-offline-warn');
            const mfVerifyBtn = document.getElementById('ocr-mf-verify-btn');
            const mfVerifyResult = document.getElementById('ocr-mf-verify-result');
            const tmVerifyBtn = document.getElementById('ocr-tm-verify-btn');
            const tmVerifyResult = document.getElementById('ocr-tm-verify-result');

            const formModalEl = document.getElementById('ocrModelFormModal');
            const testModalEl = document.getElementById('ocrModelTestModal');
            const compareModalEl = document.getElementById('ocrCompareModelsModal');
            const formEl = document.getElementById('ocr-model-form');
            const methodEl = document.getElementById('ocr-mf-method');
            const titleEl = document.getElementById('ocr-mf-title');

            const nameEl = document.getElementById('ocr-mf-name');
            const kindEl = document.getElementById('ocr-mf-kind');
            const providerEl = document.getElementById('ocr-mf-provider');
            const endpointEl = document.getElementById('ocr-mf-endpoint');
            const modelNameEl = document.getElementById('ocr-mf-model-name');
            const modelLabelEl = document.getElementById('ocr-mf-model-label');
            const languageEl = document.getElementById('ocr-mf-language');
            const resultTypeEl = document.getElementById('ocr-mf-result-type');
            const promptEl = document.getElementById('ocr-mf-prompt');
            const promptLabelEl = document.getElementById('ocr-mf-prompt-label');
            const promptColEl = document.getElementById('ocr-mf-prompt-col');
            const tempEl = document.getElementById('ocr-mf-temp');
            const tempColEl = document.getElementById('ocr-mf-temp-col');
            const secretEl = document.getElementById('ocr-mf-secret');
            const secretHintEl = document.getElementById('ocr-mf-secret-hint');
            const clearWrapEl = document.getElementById('ocr-mf-clear-secret-wrap');
            const clearCbEl = document.getElementById('ocr-mf-clear-secret');
            const rateEl = document.getElementById('ocr-mf-rate');
            const fallbackEl = document.getElementById('ocr-mf-fallback');
            const enabledEl = document.getElementById('ocr-mf-enabled');

            const endpointGrp = document.getElementById('ocr-mf-endpoint-group');
            const llamaGrp = document.getElementById('ocr-mf-llama-group');
            const promptGrp = document.getElementById('ocr-mf-prompt-group');

            const DEFAULT_PROMPT = 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.';

            function syncProviderFields() {
                const p = providerEl.value;
                const isLlama = p === 'llamaparse';
                const isLocalOpenAi = p === 'local_openai';
                endpointGrp.classList.remove('d-none');
                llamaGrp.classList.toggle('d-none', !isLlama);
                promptGrp.classList.remove('d-none');

                if (isLlama) {
                    modelLabelEl.textContent = 'Tier (agentic / cost_effective / fast)';
                    modelNameEl.placeholder = 'agentic';
                    endpointEl.placeholder = 'https://api.cloud.llamaindex.ai';
                    promptLabelEl.textContent = 'Custom Prompt (LlamaParse Agentic)';
                    tempColEl.classList.add('d-none');
                    promptColEl.classList.remove('col-md-9');
                    promptColEl.classList.add('col-12');
                } else {
                    modelLabelEl.textContent = 'Mã Model';
                    modelNameEl.placeholder = isLocalOpenAi ? 'PaddleOCR-VL' : 'gemini-3.8-flash';
                    endpointEl.placeholder = isLocalOpenAi
                        ? 'http://127.0.0.1:8000/v1'
                        : 'https://generativelanguage.googleapis.com/v1beta/openai';
                    promptLabelEl.textContent = isLocalOpenAi ? 'System Prompt (OpenAI Schema)' : 'System Prompt (VLM)';
                    tempColEl.classList.remove('d-none');
                    promptColEl.classList.remove('col-12');
                    promptColEl.classList.add('col-md-9');
                }
            }
            providerEl.addEventListener('change', syncProviderFields);

            const PRESETS = {
                llamaparse_agentic: {
                    name: 'LlamaParse (Online)',
                    kind: 'online',
                    provider: 'llamaparse',
                    endpoint: 'https://api.cloud.llamaindex.ai',
                    model_name: 'agentic',
                    language: 'vi',
                    result_type: 'markdown',
                    temperature: 0,
                    system_prompt: DEFAULT_PROMPT,
                    rate_limit_per_min: 30
                },
                gemini38: {
                    name: 'Gemini 3.8 Flash (Online)',
                    kind: 'online',
                    provider: 'openai_compatible',
                    endpoint: 'https://generativelanguage.googleapis.com/v1beta/openai',
                    model_name: 'gemini-3.8-flash',
                    temperature: 0,
                    system_prompt: DEFAULT_PROMPT,
                    rate_limit_per_min: 30
                },
                paddleocr_vl: {
                    name: 'PaddleOCR-VL (Local OpenAI Schema)',
                    kind: 'local',
                    provider: 'local_openai',
                    endpoint: 'http://127.0.0.1:8000/v1',
                    model_name: 'PaddleOCR-VL',
                    temperature: 0,
                    system_prompt: DEFAULT_PROMPT,
                    rate_limit_per_min: ''
                },
                local_vlm: {
                    name: 'LLM OCR Local (Ollama / vLLM)',
                    kind: 'local',
                    provider: 'local_openai',
                    endpoint: 'http://127.0.0.1:11434/v1',
                    model_name: 'qwen2.5vl:7b',
                    temperature: 0,
                    system_prompt: DEFAULT_PROMPT,
                    rate_limit_per_min: ''
                }
            };

            function applyPreset(key) {
                const p = PRESETS[key];
                if (!p) return;
                nameEl.value = p.name;
                kindEl.value = p.kind;
                providerEl.value = p.provider;
                endpointEl.value = p.endpoint;
                modelNameEl.value = p.model_name;
                languageEl.value = p.language || 'vi';
                resultTypeEl.value = p.result_type || 'markdown';
                tempEl.value = p.temperature;
                promptEl.value = p.system_prompt;
                rateEl.value = p.rate_limit_per_min;
                syncProviderFields();
            }

            document.querySelectorAll('.ocr-preset-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    applyPreset(btn.dataset.preset);
                });
            });

            function syncHealthUi(health, showBanner) {
                const ok = Boolean(health && health.ok);
                if (healthPillBtn && healthPillText) {
                    healthPillBtn.classList.toggle('is-online', ok);
                    healthPillBtn.classList.toggle('is-offline', !ok);
                    healthPillText.textContent = ok ? 'Dịch vụ OCR sẵn sàng' : 'Chưa kết nối dịch vụ OCR';
                    healthPillBtn.title = ok
                        ? ('Kết nối OK (' + (health.base_url || '') + ') - Bấm để kiểm tra lại')
                        : ((health?.error || 'Chưa kết nối dịch vụ OCR') + ' - Bấm để kiểm tra lại');
                }
                if (tmOfflineWarn) {
                    tmOfflineWarn.classList.toggle('d-none', ok);
                }
                if (healthBannerEl && showBanner) {
                    healthBannerEl.innerHTML = '';
                    healthBannerEl.className = 'alert mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2 ' + (ok ? 'alert-success' : 'alert-warning');
                    const left = document.createElement('div');
                    const title = document.createElement('strong');
                    title.textContent = ok
                        ? 'Kết nối dịch vụ OCR nội bộ OK: '
                        : 'Dịch vụ OCR nội bộ chưa kết nối: ';
                    const msg = document.createElement('span');
                    msg.className = 'small';
                    if (ok) {
                        const d = health.detail || {};
                        msg.textContent = (health.base_url || '') +
                            (health.latency_ms !== undefined ? (' · ' + health.latency_ms + ' ms') : '') +
                            (d.templates_loaded !== undefined ? (' · ' + d.templates_loaded + ' mẫu') : '') +
                            ' · OpenCV: ' + (d.cv2 ? 'OK' : 'Không') +
                            ' · LlamaParse SDK: ' + (d.llama_sdk ? 'OK' : 'Không');
                    } else {
                        msg.textContent = (health?.base_url || '') + ' · ' + (health?.error || 'Không thể kết nối');
                    }
                    left.appendChild(title);
                    left.appendChild(msg);
                    healthBannerEl.appendChild(left);

                    const closeBtn = document.createElement('button');
                    closeBtn.type = 'button';
                    closeBtn.className = 'btn-close btn-sm';
                    closeBtn.addEventListener('click', function () {
                        healthBannerEl.classList.add('d-none');
                    });
                    healthBannerEl.appendChild(closeBtn);
                }
            }

            async function runHealthCheck() {
                if (healthPillBtn) healthPillBtn.disabled = true;
                try {
                    const res = await fetch(healthUrl, { headers: { 'Accept': 'application/json' } });
                    const data = await res.json();
                    syncHealthUi(data, true);
                } catch (err) {
                    syncHealthUi({ ok: false, base_url: '', error: err.message || 'Lỗi mạng' }, true);
                } finally {
                    if (healthPillBtn) healthPillBtn.disabled = false;
                }
            }

            healthPillBtn?.addEventListener('click', runHealthCheck);
            document.querySelectorAll('.ocr-trigger-health-check').forEach(function (btn) {
                btn.addEventListener('click', runHealthCheck);
            });

            function buildStepLine(label, ok, detailText, skipped) {
                const row = document.createElement('div');
                row.className = 'd-flex align-items-start gap-2 small';
                const icon = document.createElement('i');
                if (skipped) {
                    icon.className = 'bi bi-dash-circle text-muted mt-1';
                } else {
                    icon.className = ok ? 'bi bi-check-circle-fill text-success mt-1' : 'bi bi-x-circle-fill text-danger mt-1';
                }
                const txtWrap = document.createElement('div');
                const strong = document.createElement('strong');
                strong.textContent = label + ': ';
                const span = document.createElement('span');
                span.textContent = detailText;
                txtWrap.appendChild(strong);
                txtWrap.appendChild(span);
                row.appendChild(icon);
                row.appendChild(txtWrap);
                return row;
            }

            function renderVerifyResult(containerEl, data) {
                if (!containerEl) return;
                containerEl.innerHTML = '';
                const overallOk = Boolean(data && data.success);
                containerEl.className = 'p-3 rounded-3 border d-flex flex-column gap-2 ' + (overallOk ? 'bg-success-subtle border-success-subtle' : 'bg-danger-subtle border-danger-subtle');

                const svc = data?.service || {};
                const svcOk = Boolean(svc.ok);
                const svcDetail = svcOk
                    ? ('Kết nối OK tới ' + (svc.base_url || '') + (svc.latency_ms !== undefined ? (' (' + svc.latency_ms + ' ms)') : ''))
                    : (svc.error || 'Chưa kết nối được tới dịch vụ OCR nội bộ');
                containerEl.appendChild(buildStepLine('Bước 1 · Dịch vụ OCR nội bộ', svcOk, svcDetail, false));

                const mod = data?.model || {};
                const modOk = Boolean(mod.ok);
                const modLat = mod.latency_ms ? (' (' + mod.latency_ms + ' ms)') : '';
                const modDetail = (mod.message || (modOk ? 'Hợp lệ' : 'Thất bại')) + modLat;
                containerEl.appendChild(buildStepLine('Bước 2 · API Key & Mô hình', modOk, modDetail, Boolean(mod.skipped)));

                if (data?.warning) {
                    const warn = document.createElement('div');
                    warn.className = 'small text-warning-emphasis fw-semibold mt-1';
                    warn.textContent = 'Lưu ý: ' + data.warning;
                    containerEl.appendChild(warn);
                }

                syncHealthUi(svc, false);
            }

            async function postVerifyPayload(payload) {
                const res = await fetch(verifyUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!res.ok) {
                    throw new Error(data.message || ('HTTP ' + res.status));
                }
                return data;
            }

            function openCreateModal(presetKey) {
                editingModelId = null;
                formEl.action = storeUrl;
                methodEl.disabled = true;
                titleEl.textContent = 'Thêm Mô Hình OCR';
                formEl.reset();
                secretEl.value = '';
                clearCbEl.checked = false;
                clearWrapEl.classList.add('d-none');
                secretHintEl.textContent = 'Để trống nếu là mô hình Local.';
                enabledEl.checked = true;
                if (mfVerifyResult) {
                    mfVerifyResult.classList.add('d-none');
                    mfVerifyResult.innerHTML = '';
                }
                if (presetKey) applyPreset(presetKey);
                syncProviderFields();
                if (typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(formModalEl).show();
                }
            }

            function openEditModal(data) {
                editingModelId = data.id || null;
                formEl.action = updateTpl.replace('__ID__', String(data.id));
                methodEl.disabled = false;
                methodEl.value = 'PUT';
                titleEl.textContent = 'Chỉnh Sửa Mô Hình OCR';
                if (mfVerifyResult) {
                    mfVerifyResult.classList.add('d-none');
                    mfVerifyResult.innerHTML = '';
                }
                nameEl.value = data.name || '';
                kindEl.value = data.kind || 'online';
                providerEl.value = data.provider || 'openai_compatible';
                endpointEl.value = data.endpoint || '';
                modelNameEl.value = data.model_name || '';
                languageEl.value = data.language || 'vi';
                resultTypeEl.value = data.result_type || 'markdown';
                tempEl.value = data.temperature ?? 0;
                promptEl.value = data.system_prompt || DEFAULT_PROMPT;
                rateEl.value = data.rate_limit_per_min || '';
                fallbackEl.value = data.fallback_model_id ? String(data.fallback_model_id) : '';
                enabledEl.checked = Boolean(data.enabled);
                secretEl.value = '';
                clearCbEl.checked = false;
                if (data.masked_secret) {
                    clearWrapEl.classList.remove('d-none');
                    secretHintEl.textContent = 'Đã lưu khóa (' + data.masked_secret + '). Để trống nếu giữ nguyên.';
                } else {
                    clearWrapEl.classList.add('d-none');
                    secretHintEl.textContent = data.provider === 'llamaparse'
                        ? 'Dán LlamaCloud API key (llx-...) để mã hóa và lưu.'
                        : 'Dán API key để mã hóa và lưu.';
                }
                syncProviderFields();
                if (typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(formModalEl).show();
                }
            }

            document.getElementById('ocr-btn-add-model')?.addEventListener('click', function () {
                openCreateModal('gemini38');
            });

            function openQuickModel(existingId, fallbackPreset) {
                if (existingId) {
                    const editBtn = Array.from(document.querySelectorAll('.ocr-btn-edit-model'))
                        .find(b => JSON.parse(b.dataset.model).id === existingId);
                    if (editBtn) {
                        openEditModal(JSON.parse(editBtn.dataset.model));
                        secretEl.focus();
                        return;
                    }
                }
                openCreateModal(fallbackPreset);
                secretEl.focus();
            }

            document.getElementById('ocr-btn-quick-gemini')?.addEventListener('click', function () {
                openQuickModel(geminiExisting, 'gemini38');
            });

            document.getElementById('ocr-btn-quick-llama')?.addEventListener('click', function () {
                openQuickModel(llamaExisting, 'llamaparse_agentic');
            });

            // Modal So Sánh Song Song
            const cmpForm = document.getElementById('ocr-compare-form');
            const cmpFile = document.getElementById('ocr-cmp-file');
            const cmpResults = document.getElementById('ocr-cmp-results');
            const cmpSubmit = document.getElementById('ocr-cmp-submit');

            document.getElementById('ocr-btn-compare-models')?.addEventListener('click', function () {
                cmpResults.classList.add('d-none');
                cmpResults.innerHTML = '';
                if (typeof bootstrap !== 'undefined' && compareModalEl) {
                    bootstrap.Modal.getOrCreateInstance(compareModalEl).show();
                }
            });

            cmpForm?.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                if (!cmpFile?.files || !cmpFile.files[0]) return;
                const selected = Array.from(document.querySelectorAll('.ocr-cmp-model-cb:checked'));
                if (selected.length === 0) {
                    cmpResults.className = 'alert alert-warning mb-0 small';
                    cmpResults.textContent = 'Hãy chọn ít nhất 1 mô hình để chạy so sánh.';
                    cmpResults.classList.remove('d-none');
                    return;
                }

                const file = cmpFile.files[0];
                cmpSubmit.disabled = true;
                cmpResults.className = 'row g-3';
                cmpResults.innerHTML = '';
                cmpResults.classList.remove('d-none');

                const cards = selected.map(function (cb) {
                    const col = document.createElement('div');
                    col.className = selected.length === 1 ? 'col-12' : 'col-md-6';
                    const card = document.createElement('div');
                    card.className = 'p-3 rounded-3 border bg-light h-100 d-flex flex-column gap-2';

                    const head = document.createElement('div');
                    head.className = 'd-flex justify-content-between align-items-center gap-2';
                    const title = document.createElement('div');
                    title.className = 'fw-semibold';
                    title.textContent = cb.dataset.name || ('Model #' + cb.value);
                    const badge = document.createElement('span');
                    badge.className = 'ocr-badge ' + (cb.dataset.kind === 'online' ? 'ocr-badge-online' : 'ocr-badge-local');
                    badge.textContent = cb.dataset.provider || '';
                    head.appendChild(title);
                    head.appendChild(badge);

                    const body = document.createElement('div');
                    body.className = 'small text-muted';
                    body.textContent = 'Đang chạy OCR...';

                    const meta = document.createElement('div');
                    meta.className = 'small text-muted mt-auto';

                    card.appendChild(head);
                    card.appendChild(body);
                    card.appendChild(meta);
                    col.appendChild(card);
                    cmpResults.appendChild(col);
                    return { id: cb.value, card: card, body: body, meta: meta };
                });

                await Promise.all(cards.map(async function (entry) {
                    try {
                        const fd = new FormData();
                        fd.append('file', file);
                        const res = await fetch(testTpl.replace('__ID__', String(entry.id)), {
                            method: 'POST',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                            body: fd
                        });
                        const data = await res.json();
                        if (!res.ok || !data.success) {
                            throw new Error(data.message || 'HTTP ' + res.status);
                        }
                        entry.card.classList.remove('bg-light');
                        entry.card.classList.add('bg-white');
                        const pre = document.createElement('pre');
                        pre.className = 'mb-0 p-2 rounded bg-light border';
                        pre.style.whiteSpace = 'pre-wrap';
                        pre.style.fontFamily = 'inherit';
                        pre.style.fontSize = '14px';
                        pre.textContent = data.text || '(Ô trống / không phát hiện chữ)';
                        entry.body.replaceWith(pre);
                        const charCount = (data.text || '').length;
                        const latTxt = data.latency_ms ? (data.latency_ms + ' ms') : '—';
                        entry.meta.textContent = 'Thời gian: ' + latTxt + ' · ' + charCount + ' ký tự';
                    } catch (err) {
                        entry.body.className = 'alert alert-danger mb-0 py-2 small';
                        entry.body.textContent = err.message || 'Lỗi kết nối dịch vụ OCR.';
                    }
                }));

                cmpSubmit.disabled = false;
            });

            document.querySelectorAll('.ocr-btn-edit-model').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    openEditModal(JSON.parse(btn.dataset.model));
                });
            });

            mfVerifyBtn?.addEventListener('click', async function () {
                if (!mfVerifyResult) return;
                mfVerifyBtn.disabled = true;
                mfVerifyResult.className = 'p-3 rounded-3 border bg-light small text-muted';
                mfVerifyResult.textContent = 'Đang kiểm tra 2 bước (dịch vụ OCR nội bộ + API key)...';
                mfVerifyResult.classList.remove('d-none');

                try {
                    const data = await postVerifyPayload({
                        model_id: editingModelId,
                        kind: kindEl.value,
                        provider: providerEl.value,
                        endpoint: endpointEl.value,
                        model_name: modelNameEl.value,
                        language: languageEl.value,
                        result_type: resultTypeEl.value,
                        secret: secretEl.value,
                        clear_secret: clearCbEl.checked ? 1 : 0
                    });
                    renderVerifyResult(mfVerifyResult, data);
                } catch (err) {
                    mfVerifyResult.className = 'alert alert-danger mb-0 small';
                    mfVerifyResult.textContent = err.message || 'Không thể kiểm tra cấu hình.';
                } finally {
                    mfVerifyBtn.disabled = false;
                }
            });

            document.querySelectorAll('.ocr-btn-verify-row').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const modelId = Number(btn.dataset.modelId);
                    const badgeEl = document.querySelector('[data-verify-badge="' + modelId + '"]');
                    btn.disabled = true;
                    if (badgeEl) {
                        badgeEl.className = 'small mt-1 text-muted ocr-verify-badge';
                        badgeEl.textContent = 'Đang kiểm tra...';
                    }
                    try {
                        const data = await postVerifyPayload({ model_id: modelId });
                        syncHealthUi(data.service || {}, !data.service?.ok);
                        if (badgeEl) {
                            const ok = Boolean(data.success);
                            badgeEl.className = 'small mt-1 ocr-verify-badge ' + (ok ? 'text-success fw-semibold' : 'text-danger');
                            const detailMsg = (!data.service?.ok)
                                ? ('Dịch vụ OCR offline')
                                : (data.model?.message || (ok ? 'Kết nối OK' : 'Thất bại'));
                            const latTxt = data.model?.latency_ms ? (' (' + data.model.latency_ms + 'ms)') : '';
                            badgeEl.textContent = (ok ? '✓ ' : '✗ ') + detailMsg + latTxt;
                        }
                    } catch (err) {
                        if (badgeEl) {
                            badgeEl.className = 'small mt-1 text-danger ocr-verify-badge';
                            badgeEl.textContent = '✗ ' + (err.message || 'Lỗi kiểm tra');
                        }
                    } finally {
                        btn.disabled = false;
                    }
                });
            });

            // Modal Thử Nghiệm OCR
            let activeTestId = null;
            const tmNameEl = document.getElementById('ocr-tm-name');
            const tmForm = document.getElementById('ocr-test-model-form');
            const tmFile = document.getElementById('ocr-tm-file');
            const tmResult = document.getElementById('ocr-tm-result');
            const tmSubmit = document.getElementById('ocr-tm-submit');

            document.querySelectorAll('.ocr-btn-test-model').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    activeTestId = btn.dataset.modelId;
                    tmNameEl.textContent = btn.dataset.modelName || '';
                    tmResult.classList.add('d-none');
                    tmResult.innerHTML = '';
                    if (tmVerifyResult) {
                        tmVerifyResult.classList.add('d-none');
                        tmVerifyResult.innerHTML = '';
                    }
                    tmFile.value = '';
                    if (typeof bootstrap !== 'undefined') {
                        bootstrap.Modal.getOrCreateInstance(testModalEl).show();
                    }
                });
            });

            tmVerifyBtn?.addEventListener('click', async function () {
                if (!activeTestId || !tmVerifyResult) return;
                tmVerifyBtn.disabled = true;
                tmVerifyResult.className = 'p-3 rounded-3 border bg-light small text-muted';
                tmVerifyResult.textContent = 'Đang kiểm tra 2 bước (dịch vụ OCR nội bộ + API key)...';
                tmVerifyResult.classList.remove('d-none');
                try {
                    const data = await postVerifyPayload({ model_id: Number(activeTestId) });
                    renderVerifyResult(tmVerifyResult, data);
                } catch (err) {
                    tmVerifyResult.className = 'alert alert-danger mb-0 small';
                    tmVerifyResult.textContent = err.message || 'Không thể kiểm tra.';
                } finally {
                    tmVerifyBtn.disabled = false;
                }
            });

            tmForm?.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                if (!activeTestId || !tmFile.files || !tmFile.files[0]) return;
                tmSubmit.disabled = true;
                tmResult.className = 'p-3 rounded-3 border bg-light small text-muted';
                tmResult.textContent = 'Đang gửi ảnh tới mô hình OCR...';
                tmResult.classList.remove('d-none');

                try {
                    const fd = new FormData();
                    fd.append('file', tmFile.files[0]);
                    const res = await fetch(testTpl.replace('__ID__', String(activeTestId)), {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: fd
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        throw new Error(data.message || 'Thử nghiệm thất bại (HTTP ' + res.status + ')');
                    }
                    tmResult.className = 'p-3 rounded-3 border bg-white';
                    const pre = document.createElement('div');
                    pre.className = 'fw-semibold mb-2';
                    pre.textContent = data.text || '(Ô trống / không phát hiện chữ)';
                    const meta = document.createElement('div');
                    meta.className = 'small text-muted';
                    const confTxt = (data.conf !== null && data.conf !== undefined)
                        ? Math.round(data.conf * 100) + '%'
                        : 'Không trả độ tin cậy';
                    meta.textContent = 'Độ tin cậy: ' + confTxt + (data.latency_ms ? ' · ' + data.latency_ms + ' ms' : '');
                    tmResult.innerHTML = '';
                    tmResult.appendChild(pre);
                    tmResult.appendChild(meta);
                } catch (err) {
                    tmResult.className = 'alert alert-danger mb-0 small';
                    tmResult.textContent = err.message || 'Lỗi kết nối dịch vụ OCR.';
                } finally {
                    tmSubmit.disabled = false;
                }
            });
        });
    </script>
@endpush
