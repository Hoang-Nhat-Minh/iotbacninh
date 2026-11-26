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
            <div class="ocr-card-surface d-flex flex-column gap-3">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0">Xuất dữ liệu</h5>
                    <span class="ocr-badge ocr-badge-ready">Thực thi ở Phase 4</span>
                </div>

                <!-- Phạm vi xuất -->
                <div class="d-flex flex-wrap gap-2" id="ocr-export-scopes">
                    <label class="ocr-scope-pill">
                        <input type="radio" name="export_scope" value="single" class="form-check-input mt-0">
                        <span>Phiếu này</span>
                    </label>
                    <label class="ocr-scope-pill is-selected">
                        <input type="radio" name="export_scope" value="batch" class="form-check-input mt-0" checked>
                        <span>Cả đợt ({{ $totalFormsCount }} phiếu)</span>
                    </label>
                    <label class="ocr-scope-pill">
                        <input type="radio" name="export_scope" value="selected" class="form-check-input mt-0">
                        <span>Phiếu đang chọn</span>
                    </label>
                </div>

                <!-- Lọc theo mẫu phiếu -->
                <div>
                    <label class="form-label mb-1" for="ocr-export-template">Mẫu phiếu áp dụng</label>
                    <select id="ocr-export-template" class="form-select">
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
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="docx" checked>
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Word · .docx</strong>
                            <span class="text-muted" style="font-size: 13px;">Điền chữ đã sửa vào đúng file mẫu gốc, ô ☐ thành ☒</span>
                        </span>
                    </label>

                    <label class="ocr-format-card is-selected">
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="xlsx" checked>
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Excel · .xlsx</strong>
                            <span class="text-muted" style="font-size: 13px;">Mỗi loại phiếu một sheet, mỗi trường một cột, tách cột ô tick</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="md">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Markdown · .md</strong>
                            <span class="text-muted" style="font-size: 13px;">Render theo <code>template.md.j2</code>, nhóm theo Phần</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="knowledge">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Kho tri thức RAG</strong>
                            <span class="text-muted" style="font-size: 13px;">Nạp vào <code>/labeler/knowledge</code>, bỏ toàn bộ <code>pii: true</code></span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="json">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">JSON đầy đủ</strong>
                            <span class="text-muted" style="font-size: 13px;">Toạ độ, độ tin cậy, từ OCR, lịch sử và đánh dấu</span>
                        </span>
                    </label>

                    <label class="ocr-format-card">
                        <input type="checkbox" class="form-check-input mt-1 ocr-format-check" value="training">
                        <span class="d-flex flex-column gap-1">
                            <strong style="font-size: 15px;">Bộ dữ liệu huấn luyện</strong>
                            <span class="text-muted" style="font-size: 13px;">Ảnh cắt dòng + <code>labels.jsonl</code> để fine-tune OCR</span>
                        </span>
                    </label>
                </div>

                <!-- Chọn Kho tri thức RAG đích -->
                <div>
                    <label class="form-label mb-1" for="ocr-export-kb">Kho tri thức RAG đích (khi đẩy tri thức)</label>
                    <select id="ocr-export-kb" class="form-select">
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
                        <input type="checkbox" class="form-check-input mt-0" checked>
                        <span>Chỉ lấy phiếu không còn dấu đỏ</span>
                    </label>
                    <label class="d-flex align-items-center gap-2 mb-0">
                        <input type="checkbox" class="form-check-input mt-0">
                        <span>Kèm ghi chú và dấu màu</span>
                    </label>
                </div>

                <div class="mt-auto pt-3 border-top d-flex flex-wrap justify-content-between align-items-center gap-2"
                    style="border-color: var(--ocr-divider) !important;">
                    <span class="small text-muted">{{ $eligibleFormsCount }}/{{ $totalFormsCount }} phiếu đủ điều kiện xuất</span>
                    <button type="button" class="btn btn-primary-gradient px-4" id="ocr-export-submit-btn" disabled>
                        <i class="bi bi-download"></i>
                        <span>Xuất 2 định dạng (Phase 4)</span>
                    </button>
                </div>
            </div>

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
                            <div class="ocr-excel-row">
                                <span class="ocr-excel-cell mono">B1-0125</span>
                                <span class="ocr-excel-cell">B1</span>
                                <span class="ocr-excel-cell">Đã duyệt</span>
                                <span class="ocr-excel-cell">Hoa thâm, có mốc trắng…</span>
                            </div>
                            <div class="ocr-excel-row">
                                <span class="ocr-excel-cell mono">B1-0126</span>
                                <span class="ocr-excel-cell">B1</span>
                                <span class="ocr-excel-cell">Đã duyệt</span>
                                <span class="ocr-excel-cell">Lá non chuyển nâu, chùm hoa…</span>
                            </div>
                            <div class="ocr-excel-row">
                                <span class="ocr-excel-cell mono">B1-0127</span>
                                <span class="ocr-excel-cell">B1</span>
                                <span class="ocr-excel-cell">Đang đối soát</span>
                                <span class="ocr-excel-cell">Chùm hoa bị thâm đen từ đầu ngọn…</span>
                            </div>
                        @endforelse
                    </div>
                </div>

                <div class="ocr-code-preview flex-grow-1 p-4" style="border-radius: 14px;">
                    <div class="ocr-section-kicker mb-2" style="color: #c9c8d6;">XEM TRƯỚC MARKDOWN</div>## Phần I. Nhận dạng sâu đục cuống quả và bệnh sương mai

**Câu 8.** Nhận biết quả bị sâu đục cuống bằng dấu hiệu nào?
- [x] Có phân sâu màu nâu ở cuống
- [ ] Có lỗ nhỏ ở cuống quả
- [x] Quả rụng khi còn non

**Câu 9.** Dấu hiệu đầu tiên của bệnh sương mai…
&gt; Chùm hoa bị thâm đen từ đầu ngọn, sáng sớm thấy lớp mốc trắng như bụi

&lt;!-- phieu: B1-0127 · trang_thai: mau_xem_truoc --&gt;</div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const scopePills = document.querySelectorAll('#ocr-export-scopes .ocr-scope-pill');
            scopePills.forEach(function (pill) {
                const radio = pill.querySelector('input[type="radio"]');
                if (!radio) return;
                radio.addEventListener('change', function () {
                    scopePills.forEach(p => p.classList.remove('is-selected'));
                    if (radio.checked) {
                        pill.classList.add('is-selected');
                    }
                });
            });

            const formatCards = document.querySelectorAll('#ocr-export-formats .ocr-format-card');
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
                    const span = submitBtn.querySelector('span');
                    if (span) {
                        span.textContent = count > 0
                            ? `Xuất ${count} định dạng (Phase 4)`
                            : 'Chọn ít nhất 1 định dạng (Phase 4)';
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
