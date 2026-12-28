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

                <!-- Chế độ xuất: bản nháp Word nhận cả phần chưa duyệt, không ghi gì vào DB -->
                @php $draftMode = (string) old('draft', '0') === '1'; @endphp
                <div class="d-flex flex-wrap gap-2" id="ocr-export-modes" role="radiogroup" aria-label="Chế độ xuất">
                    <label class="ocr-scope-pill">
                        <input type="radio" name="draft" value="0" class="form-check-input mt-0" @checked(!$draftMode)>
                        <span>Xuất chính thức</span>
                    </label>
                    <label class="ocr-scope-pill">
                        <input type="radio" name="draft" value="1" class="form-check-input mt-0" @checked($draftMode)>
                        <span>Bản nháp Word (gồm phần chưa duyệt)</span>
                    </label>
                </div>
                <div class="alert alert-info small mb-0 d-none" data-export-mode="draft">
                    <input type="hidden" name="formats[]" value="docx" disabled>
                    <div class="mb-2">Chỉ xuất Word để xem và hỏi chuyên gia. Không lưu bản chụp, không đẩy vào Kho tri thức, không đổi trạng thái duyệt.</div>
                    <div class="d-flex flex-wrap gap-2 text-dark">
                        <span class="px-2 rounded" style="background: #BDD7EE;">Chưa duyệt</span>
                        <span class="px-2 rounded" style="background: #F9B074;">Nghi ngờ / nhờ xem chéo</span>
                        <span class="px-2 rounded" style="background: #FFFF00;">Thắc mắc chờ chuyên gia, có comment</span>
                    </div>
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

                @php
                    $selectedFormIds = array_map('strval', (array) old('form_ids', request()->filled('form') ? [request('form')] : []));
                @endphp
                <label id="ocr-form-choice">Phiếu đã duyệt
                    <select name="form_ids[]" class="form-select" multiple>
                        @foreach ($formChoices as $choice)
                            @php
                                $openRed = (int) ($choice->open_red_marks ?? 0);
                            @endphp
                            <option value="{{ $choice->id }}"
                                data-open-red="{{ $openRed }}"
                                data-status="{{ $choice->status }}"
                                @selected(in_array((string) $choice->id, $selectedFormIds, true))>
                                {{ $choice->code ?: '#'.$choice->id }}{{ $openRed > 0 ? ' (còn ' . $openRed . ' dấu đỏ)' : '' }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <label id="ocr-draft-form-choice" hidden>Phiếu đã OCR xong
                    <select name="form_ids[]" class="form-select" multiple disabled>
                        @foreach ($draftChoices as $choice)
                            @php
                                $draftNotes = array_filter([
                                    $choice->pending_fields > 0 ? $choice->pending_fields . ' trường chưa duyệt' : null,
                                    $choice->open_red_marks > 0 ? $choice->open_red_marks . ' thắc mắc chờ chuyên gia' : null,
                                ]);
                            @endphp
                            <option value="{{ $choice->id }}" @selected(in_array((string) $choice->id, $selectedFormIds, true))>
                                {{ $choice->code ?: '#'.$choice->id }}{{ $draftNotes ? ' (' . implode(', ', $draftNotes) . ')' : '' }}
                            </option>
                        @endforeach
                    </select>
                </label>
                @if ($blockedForms->isNotEmpty())
                    <div class="alert alert-warning small mb-0" role="status" data-export-mode="official">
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
                        @foreach ($batches as $batch)
                            @php
                                $eligibleClean = (int) ($batch->eligible_without_red ?? 0);
                                $totalExportable = (int) ($batch->total_exportable ?? 0);
                            @endphp
                            <option value="{{ $batch->id }}"
                                data-eligible-without-red="{{ $eligibleClean }}"
                                data-total-exportable="{{ $totalExportable }}"
                                @selected((string) old('batch_id') === (string) $batch->id)>
                                {{ $batch->name }}{{ $eligibleClean === 0 && $totalExportable > 0 ? ' (chỉ có phiếu còn dấu đỏ)' : '' }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <label id="ocr-draft-batch-choice" hidden>Đợt nhập
                    <select name="batch_id" class="form-select" disabled>
                        @foreach ($draftBatches as $batch)
                            <option value="{{ $batch->id }}" @selected((string) old('batch_id') === (string) $batch->id)>
                                {{ $batch->name }} ({{ $batch->draft_count }} phiếu)
                            </option>
                        @endforeach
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
                <div class="ocr-format-grid" id="ocr-export-formats" data-export-mode="official">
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

                <label class="ocr-format-card" data-export-mode="official">
                    <input type="checkbox" name="formats[]" class="form-check-input mt-1 ocr-format-check" value="knowledge_files">
                    <span>Tải bộ tri thức theo phần (.md và .jsonl)</span>
                </label>
                <!-- Chọn Kho tri thức RAG đích -->
                <div data-export-mode="official">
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
                    <label class="d-flex align-items-center gap-2 mb-0" data-export-mode="official">
                        <input type="hidden" name="without_red" value="0">
                        <input type="checkbox" name="without_red" id="ocr-without-red-check" value="1" class="form-check-input mt-0" @checked((string) old('without_red', '1') === '1')>
                        <span>Chỉ lấy phiếu không còn dấu đỏ</span>
                    </label>
                    <label class="d-flex align-items-center gap-2 mb-0" data-export-mode="official">
                        <input type="checkbox" name="with_marks" value="1" class="form-check-input mt-0" @checked((bool) old('with_marks', false))>
                        <span>Kèm ghi chú và dấu màu</span>
                    </label>
                    <div id="ocr-export-block-hint" class="small text-danger fw-semibold d-none" role="status"></div>
                </div>

                <div class="mt-auto pt-3 border-top d-flex flex-wrap justify-content-between align-items-center gap-2"
                    style="border-color: var(--ocr-divider) !important;">
                    <span class="small text-muted" data-export-mode="official">{{ $eligibleFormsCount }}/{{ $totalFormsCount }} phiếu đủ điều kiện xuất</span>
                    <span class="small text-muted d-none" data-export-mode="draft">{{ $draftChoices->count() }}/{{ $totalFormsCount }} phiếu xuất được bản nháp</span>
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
            const modePills = document.querySelectorAll('#ocr-export-modes .ocr-scope-pill');
            const scopePills = document.querySelectorAll('#ocr-export-scopes .ocr-scope-pill');
            const draftFormsSelect = document.querySelector('#ocr-draft-form-choice select');
            const draftBatchSelect = document.querySelector('#ocr-draft-batch-choice select');
            const formsSelect = document.querySelector('#ocr-form-choice select');
            const batchSelect = document.querySelector('#ocr-batch-choice select');
            const withoutRedCheck = document.getElementById('ocr-without-red-check');
            const kbSelect = document.getElementById('ocr-export-kb');
            const blockHint = document.getElementById('ocr-export-block-hint');
            const formatCards = document.querySelectorAll('.ocr-format-card');
            const submitBtn = document.getElementById('ocr-export-submit-btn');

            function isDraft() {
                return document.querySelector('[name="draft"]:checked')?.value === '1';
            }

            function updateDraftButtonState() {
                const batch = document.querySelector('[name="scope"]:checked')?.value === 'batch';
                const select = batch ? draftBatchSelect : draftFormsSelect;
                const ready = Array.from(select.selectedOptions).some(o => o.value);
                blockHint.classList.add('d-none');
                submitBtn.disabled = !ready;
                submitBtn.querySelector('span').textContent = ready ? 'Xuất bản nháp Word'
                    : (select.options.length === 0 ? 'Chưa có phiếu OCR xong' : 'Chọn ít nhất 1 phiếu');
            }

            function updateExportButtonState() {
                if (isDraft()) {
                    updateDraftButtonState();
                    return;
                }
                let formatCount = 0;
                let needsKnowledgeBase = false;
                formatCards.forEach(function (card) {
                    const cb = card.querySelector('.ocr-format-check');
                    if (cb && cb.checked) {
                        card.classList.add('is-selected');
                        formatCount++;
                        if (cb.value === 'knowledge') needsKnowledgeBase = true;
                    } else {
                        card.classList.remove('is-selected');
                    }
                });

                const scope = document.querySelector('[name="scope"]:checked')?.value || 'single';
                const filterRed = Boolean(withoutRedCheck && withoutRedCheck.checked);
                let blockBtnText = null;
                let blockReason = '';

                if (formatCount === 0) {
                    blockBtnText = 'Chọn ít nhất 1 định dạng';
                } else if (needsKnowledgeBase && (!kbSelect || !kbSelect.value)) {
                    blockBtnText = 'Chưa có Kho tri thức đích';
                    blockReason = 'Vui lòng tạo/kích hoạt Kho tri thức RAG đích trước khi chọn nạp Kho tri thức.';
                } else if (scope === 'batch') {
                    const opt = batchSelect?.selectedOptions?.[0] || null;
                    if (!opt || !opt.value) {
                        blockBtnText = 'Chưa có đợt đủ điều kiện xuất';
                    } else if (filterRed && Number(opt.dataset.eligibleWithoutRed || '0') === 0) {
                        blockBtnText = 'Đợt còn dấu đỏ — xử lý hoặc bỏ lọc';
                        blockReason = 'Các phiếu đã duyệt trong đợt này vẫn còn dấu đỏ. Hãy đóng dấu đỏ hoặc bỏ chọn “Chỉ lấy phiếu không còn dấu đỏ”.';
                    }
                } else {
                    const selectedOpts = Array.from(formsSelect?.selectedOptions || []).filter(o => o.value);
                    if (selectedOpts.length === 0) {
                        blockBtnText = formsSelect && formsSelect.options.length > 0
                            ? 'Chọn ít nhất 1 phiếu'
                            : 'Chưa có phiếu đủ điều kiện xuất';
                    } else if (filterRed && selectedOpts.some(o => Number(o.dataset.openRed || '0') > 0 || o.dataset.status !== 'approved')) {
                        blockBtnText = 'Phiếu còn dấu đỏ — xử lý hoặc bỏ lọc';
                        blockReason = 'Phiếu đang chọn còn dấu đỏ chưa xử lý. Hãy đóng dấu đỏ trong phiếu hoặc bỏ chọn “Chỉ lấy phiếu không còn dấu đỏ” để mở khóa nút Xuất.';
                    }
                }

                if (blockHint) {
                    blockHint.textContent = blockReason;
                    blockHint.classList.toggle('d-none', !blockReason);
                }

                if (submitBtn) {
                    submitBtn.disabled = blockBtnText !== null;
                    const span = submitBtn.querySelector('span');
                    if (span) {
                        span.textContent = blockBtnText || `Xuất ${formatCount} định dạng`;
                    }
                }
            }

            function updateScope() {
                const scope = document.querySelector('[name="scope"]:checked').value;
                const draft = isDraft();
                // Phần của chế độ không dùng phải bị khoá để trình duyệt không gửi lên máy chủ.
                document.querySelectorAll('[data-export-mode]').forEach(function (el) {
                    const active = (el.dataset.exportMode === 'draft') === draft;
                    el.classList.toggle('d-none', !active);
                    el.querySelectorAll('input, select').forEach(input => { input.disabled = !active; });
                });
                [[formsSelect, false], [draftFormsSelect, true], [batchSelect, false], [draftBatchSelect, true]].forEach(function ([select, forDraft]) {
                    const picksForms = select === formsSelect || select === draftFormsSelect;
                    const active = forDraft === draft && picksForms === (scope !== 'batch');
                    if (picksForms) select.multiple = scope === 'selected';
                    select.disabled = !active;
                    select.required = active;
                    select.closest('label').hidden = !active;
                });
                [...modePills, ...scopePills].forEach(p => p.classList.toggle('is-selected', p.querySelector('input').checked));
                updateExportButtonState();
            }

            [...modePills, ...scopePills].forEach(p => p.addEventListener('change', updateScope));
            [formsSelect, draftFormsSelect, batchSelect, draftBatchSelect].forEach(s => s.addEventListener('change', updateExportButtonState));
            withoutRedCheck?.addEventListener('change', updateExportButtonState);
            kbSelect?.addEventListener('change', updateExportButtonState);
            formatCards.forEach(function (card) {
                const cb = card.querySelector('.ocr-format-check');
                if (cb) {
                    cb.addEventListener('change', updateExportButtonState);
                }
            });
            updateScope();
        });
    </script>
@endpush
