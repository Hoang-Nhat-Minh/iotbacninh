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
                    Tổng hợp phiếu đã duyệt để xuất Word, Excel, Markdown, JSON, bộ dữ liệu huấn luyện hoặc nạp vào RAG Knowledge Base.
                </p>
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="dash-card h-100 d-flex align-items-center gap-3">
                    <div class="ocr-kpi-icon" style="background: rgba(79, 70, 229, 0.1); color: var(--labeler-primary);">
                        <i class="bi bi-file-earmark-word"></i>
                    </div>
                    <div>
                        <div class="fw-bold">Word (.docx) &amp; Excel (.xlsx)</div>
                        <div class="text-muted-labeler">Điền mẫu gốc &amp; tổng hợp theo từng loại phiếu (Phase 4).</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="dash-card h-100 d-flex align-items-center gap-3">
                    <div class="ocr-kpi-icon" style="background: rgba(16, 185, 129, 0.1); color: #059669;">
                        <i class="bi bi-database-fill-up"></i>
                    </div>
                    <div>
                        <div class="fw-bold">Đẩy vào RAG Knowledge Base</div>
                        <div class="text-muted-labeler">Loại bỏ toàn bộ trường <code>pii: true</code> trước khi nạp (Phase 4).</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="dash-card h-100 d-flex align-items-center gap-3">
                    <div class="ocr-kpi-icon" style="background: rgba(245, 158, 11, 0.1); color: #d97706;">
                        <i class="bi bi-archive"></i>
                    </div>
                    <div>
                        <div class="fw-bold">Markdown / JSON / Training ZIP</div>
                        <div class="text-muted-labeler">Xuất dữ liệu kiểm chứng và ảnh cắt dòng fine-tune (Phase 4).</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-7">
                <div class="dash-card h-100">
                    <h6 class="fw-bold mb-3">
                        <i class="bi bi-check2-square text-primary me-2"></i>
                        Thống Kê Phiếu Đã Duyệt Theo Mẫu
                    </h6>
                    <div class="table-responsive">
                        <table class="table table-labeler align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Mã mẫu</th>
                                    <th>Tên mẫu phiếu</th>
                                    <th class="text-end">Số phiếu đã duyệt</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($templates as $tpl)
                                    <tr>
                                        <td class="mono fw-bold text-primary">{{ $tpl->template_id }}</td>
                                        <td>{{ $tpl->title }}</td>
                                        <td class="text-end">
                                            <span class="badge badge-soft-success">
                                                {{ $approvedCounts[$tpl->template_id] ?? 0 }} phiếu
                                            </span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center py-4 text-muted-labeler">
                                            Chưa có mẫu phiếu nào được đồng bộ.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="dash-card h-100">
                    <h6 class="fw-bold mb-3">
                        <i class="bi bi-database-fill-gear text-primary me-2"></i>
                        Kho Tri Thức RAG Đích Hiện Có
                    </h6>
                    @forelse ($knowledgeBases as $kb)
                        <div class="p-3 rounded-3 mb-2" style="background: #f8fafc; border: 1px solid var(--labeler-border);">
                            <div class="fw-semibold">{{ $kb->name }}</div>
                            <div class="text-muted-labeler small">{{ $kb->description ?: 'Kho tri thức RAG sẵn sàng nhận dữ liệu.' }}</div>
                        </div>
                    @empty
                        <div class="text-muted-labeler py-3">
                            Chưa có Kho tri thức nào ở trạng thái hoạt động. Có thể tạo mới tại mục <strong>RAG Knowledge Base</strong>.
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
@endsection
