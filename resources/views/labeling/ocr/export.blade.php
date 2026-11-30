@extends('layouts.labeler')

@section('title', 'Xuất Dữ Liệu OCR & Nạp Kho Tri Thức')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    <div class="ocr-page">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-box-arrow-up-right text-primary me-2"></i>
                    Xuất Dữ Liệu OCR &amp; Đẩy Kho Tri Thức
                </h4>
                <p class="page-subtitle">
                    Chọn phạm vi và định dạng xuất từ dữ liệu đã duyệt, hoặc đẩy tri thức đã làm sạch vào RAG Knowledge Base.
                </p>
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div class="ocr-export-grid">
            <!-- Cột trái: Bảng cấu hình xuất dữ liệu (mockup 08) -->
            <form method="post" action="{{ route('labeler.ocr.export.generate') }}" class="ocr-card-surface d-flex flex-column gap-3">
                @csrf
                @if ($errors->any())<p class="text-danger">{{ $errors->first() }}</p>@endif
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0">Xuất dữ liệu</h5>

                </div>

                <!-- Phạm vi xuất -->
                <div class="d-flex flex-wrap gap-2" id="ocr-export-scopes">
                    <label class="ocr-scope-pill">
                        <input type="radio" name="scope" value="single" class="form-check-input mt-0" @checked(request()->has('form'))>
                        <span>Phiếu này</span>
                    </label>
                    <label class="ocr-scope-pill is-selected">
                        <input type="radio" name="scope" value="batch" class="form-check-input mt-0">
                        <span>Cả đợt</span>
                    </label>
                    <label class="ocr-scope-pill">
                        <input type="radio" name="scope" value="selected" class="form-check-input mt-0" @checked(!request()->has('form'))>
                        <span>Phiếu đang chọn</span>
                    </label>
                </div>

                <label id="ocr-form-choice">Phiếu đã duyệt
                    <select name="form_ids[]" class="form-select" multiple>
                        @foreach ($formChoices as $choice)
                            <option value="{{ $choice->id }}" @selected(request('form') == $choice->id)>{{ $choice->code ?: '#'.$choice->id }}</option>
                        @endforeach
                    </select>
                </label>
                @if ($blockedForms->isNotEmpty())
                    <div class="alert alert-warning small mb-0" role="status">
                        <div class="fw-semibold mb-1">
                            {{ $blockedFormsTotal }} phiếu bị chặn khi xuất mặc định (sửa một trường sau khi duyệt sẽ huỷ duyệt trường đó):
                        </div>
                        <ul class="mb-0 ps-3">
                            @foreach ($blockedForms as $blocked)
                                <li>
                                    <a href="{{ route('labeler.ocr.forms.show', $blocked['form']) }}">{{ $blocked['form']->code ?: '#'.$blocked['form']->id }}</a>:
                                    @if ($blocked['pending_count'] > 0)
                                        còn {{ $blocked['pending_count'] }} trường chưa duyệt
                                        — {{ implode('; ', $blocked['pending']) }}{{ $blocked['pending_count'] > count($blocked['pending']) ? '; …' : '' }}.
                                    @endif
                                    @if ($blocked['red'] > 0)
                                        còn {{ $blocked['red'] }} dấu đỏ chưa xử lý{{ $blocked['in_choices'] ? ' (đã có trong danh sách chọn nếu bỏ chọn “Chỉ lấy phiếu không còn dấu đỏ”)' : '' }}.
                                    @endif
                                    @if ($blocked['pending_count'] === 0 && $blocked['red'] === 0)
                                        phiếu chưa ở trạng thái đã duyệt — mở phiếu và bấm “Duyệt cả trang”.
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($blockedFormsTotal > $blockedForms->count())
                            <div class="mt-1 text-muted">
                                Đang hiển thị {{ $blockedForms->count() }}/{{ $blockedFormsTotal }} phiếu đầu tiên.
                            </div>
                        @endif
                    </div>
                @endif
                <label id="ocr-batch-choice" hidden>Đợt nhập
                    <select name="batch_id" class="form-select">
                        @foreach ($batches as $batch)<option value="{{ $batch->id }}">{{ $batch->name }}</option>@endforeach
                    </select>
                </label>
                <!-- Lọc theo mẫu phiếu -->
                <div>
                    <label class="form-label mb-1" for="ocr-export-template">Mẫu phiếu áp dụng</label>
                    <select name="template_id" id="ocr-export-template" class="form-select">
                        <option value="">Tất cả mẫu ({{ $templates->count() }} mẫu đã đồng bộ)</option>
                        @foreach ($templates as $tpl)
                            <option value="{{ $tpl->template_id }}">
                                {{ strtoupper($tpl->template_id) }} · {{ $tpl->title }} ({{ $approvedCounts[$tpl->template_id] ?? 0 }} đã duyệt)
                            </option>
                        @endforeach
                    </select>
                </div>

                <!-- Lưới 6 định dạng -->
                <div class="ocr-format-grid" id="ocr-export-formats">
                    <label class="ocr-format-card is-selected">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="docx" checked>
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Word · .docx</strong>
                            <span class="text-muted" style="font-size: 13px;">Điền chữ đã sửa vào đúng file mẫu gốc, ô ☐ thành ☒</span>
                        </span>
                    </label>

                    <label class="ocr-format-card is-selected">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="xlsx" checked>
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Excel · .xlsx</strong>
                            <span class="text-muted" style="font-size: 13px;">Mỗi loại phiếu một sheet, mỗi trường một cột, tách cột ô tick</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="md">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Markdown · .md</strong>
                            <span class="text-muted" style="font-size: 13px;">Nhóm theo phần, giữ mã trường để nhập lại Markdown</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="knowledge">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Kho tri thức RAG</strong>
                            <span class="text-muted" style="font-size: 13px;">Nạp vào <code>/labeler/knowledge</code>, bỏ toàn bộ <code>pii: true</code></span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="json">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">JSON đầy đủ</strong>
                            <span class="text-muted" style="font-size: 13px;">Toạ độ, độ tin cậy, từ OCR, lịch sử và đánh dấu</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="training">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Bộ dữ liệu huấn luyện</strong>
                            <span class="text-muted" style="font-size: 13px;">Ảnh cắt dòng + <code>labels.jsonl</code> để fine-tune OCR</span>
                        </span>
                    </label>
                </div>

                <label class="ocr-format-card">
                    <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="knowledge_files">
                    <span>Tải bộ tri thức theo phần (.md và .jsonl)</span>
                </label>
                <!-- Chọn Kho tri thức RAG đích -->
                <div>
                    <label class="form-label mb-1" for="ocr-export-kb">Kho tri thức RAG đích (khi đẩy tri thức)</label>
                    <select name="knowledge_base_id" id="ocr-export-kb" class="form-select">
                        @forelse ($knowledgeBases as $kb)
                            <option value="{{ $kb->id }}">{{ $kb->name }}</option>
                        @empty
                            <option value="">Chưa có Kho tri thức đang hoạt động</option>
                        @endforelse
                    </select>
                </div>

                <!-- Tùy chọn lọc -->
                <div class="d-flex flex-column gap-2">
                    <label class="d-flex align-items-center gap-2 mb-0">
                        <input type="hidden" name="without_red" value="0"><input type="checkbox" name="without_red" value="1" class="form-check-input mt-0" checked>
                        <span>Chỉ lấy phiếu không còn dấu đỏ</span>
                    </label>
                    <label class="d-flex align-items-center gap-2 mb-0">
                        <input type="checkbox" name="with_marks" value="1" class="form-check-input mt-0">
                        <span>Kèm ghi chú và dấu màu</span>
                    </label>
                </div>

                <div class="mt-auto pt-3 border-top d-flex flex-wrap justify-content-between align-items-center gap-2"
                    style="border-color: var(--ocr-divider) !important;">
                    <span class="small text-muted">{{ $eligibleFormsCount }}/{{ $totalFormsCount }} phiếu đủ điều kiện xuất</span>
                    <button type="submit" class="btn btn-primary-gradient px-4" id="ocr-export-submit-btn">
                        <i class="bi bi-download"></i>
                        <span>Xuất 2 định dạng</span>
                    </button>
                </div>
            </form>

            <!-- Cột phải: Xem trước Excel & Markdown (mockup 08) -->
            <div class="d-flex flex-column gap-3">
                <div class="ocr-card-surface d-flex flex-column gap-3">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="ocr-section-kicker">Xem trước Excel</span>
                        <span class="small text-muted">
                            {{ $previewForms->isNotEmpty() ? 'Dữ liệu từ DB' : 'Mẫu minh hoạ cấu trúc cột' }}
                        </span>
                    </div>

                    <div class="ocr-excel-preview">
                        <div class="ocr-excel-row ocr-excel-head">
                            <span class="ocr-excel-cell">ma_phieu</span>
                            <span class="ocr-excel-cell">mau</span>
                            <span class="ocr-excel-cell">trang_thai</span>
                            <span class="ocr-excel-cell">noi_dung_trich</span>
                        </div>
                        @forelse ($previewForms as $pf)
                            @php
                                $firstField = $pf->fields->first();
                            @endphp
                            <div class="ocr-excel-row">
                                <span class="ocr-excel-cell mono">{{ $pf->code ?: '#OCR-' . $pf->id }}</span>
                                <span class="ocr-excel-cell">{{ strtoupper($pf->template_id) }}</span>
                                <span class="ocr-excel-cell">{{ __('ocr.form_statuses.' . $pf->status, [], 'vi') }}</span>
                                <span class="ocr-excel-cell">{{ $firstField?->value ?: ($firstField?->ocr_text ?: 'Chưa có dữ liệu trường') }}</span>
                            </div>
                        @empty
                            <p class="text-muted p-2">Chưa có phiếu đã duyệt.</p>
                        @endforelse
                    </div>
                </div>

                <div class="ocr-code-preview flex-grow-1 p-4" style="border-radius: 14px;">
                    <div class="ocr-section-kicker mb-2">Xem trước Markdown</div>
                    @if ($previewForms->first())
                        <pre class="text-wrap text-light">{{ '# '.($previewForms->first()->code ?: 'Phiếu '.$previewForms->first()->id) }}
@foreach ($previewForms->first()->fields->take(3) as $field)
{{ '**'.$field->field_key.'**' }}
{{ '> '.$field->value }}
@endforeach</pre>
                    @else
                        <span>Chưa có nội dung để xem trước.</span>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const scopePills = document.querySelectorAll('#ocr-export-scopes .ocr-scope-pill');
            function updateScope() {
                const scope = document.querySelector('[name="scope"]:checked').value;
                const forms = document.querySelector('#ocr-form-choice select');
                forms.multiple = scope === 'selected';
                forms.disabled = scope === 'batch';
                forms.required = !forms.disabled;
                document.querySelector('#ocr-form-choice').hidden = forms.disabled;
                document.querySelector('#ocr-batch-choice').hidden = !forms.disabled;
                scopePills.forEach(p => p.classList.toggle('is-selected', p.querySelector('input').checked));
            }
            scopePills.forEach(p => p.addEventListener('change', updateScope));
            updateScope();
            const formatCards = document.querySelectorAll('.ocr-format-card');
            const submitBtn = document.getElementById('ocr-export-submit-btn');

            function updateFormatSelection() {
                let count = 0;
                formatCards.forEach(function (card) {
                    const cb = card.querySelector('.ocr-format-check');
                    if (cb && cb.checked) {
                        card.classList.add('is-selected');
                        count++;
                    } else {
                        card.classList.remove('is-selected');
                    }
                });
                if (submitBtn) {
                    submitBtn.disabled = count === 0;
                    const span = submitBtn.querySelector('span');
                    if (span) {
                        span.textContent = count > 0
                            ? `Xuất ${count} định dạng`
                            : 'Chọn ít nhất 1 định dạng';
                    }
                }
            }

            formatCards.forEach(function (card) {
                const cb = card.querySelector('.ocr-format-check');
                if (cb) {
                    cb.addEventListener('change', updateFormatSelection);
                }
            });
            updateFormatSelection();
        });
    </script>
@endpush
