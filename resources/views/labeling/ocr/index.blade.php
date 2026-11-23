@extends('layouts.labeler')

@section('title', 'Số Hoá Phiếu (OCR) - Danh Sách Phiếu Khảo Sát')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    <div class="ocr-page">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-file-earmark-text-fill text-primary me-2"></i>
                    Phiếu Khảo Sát (OCR)
                </h4>
                <p class="page-subtitle">
                    Quản lý phiếu khảo sát B1–B4{{ $canViewPii ? ' và danh sách ký nhận DS5/DS6' : '' }}, theo dõi tiến độ nhận dạng chữ viết tay và đối soát.
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }}">
                    <span class="ocr-dot"></span>
                    {{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}
                </span>

                @if ($activeJobsCount > 0)
                    <span class="badge badge-soft-info px-3 py-2">
                        <i class="bi bi-hourglass-split me-1"></i>
                        Đang xử lý {{ $activeJobsCount }} tác vụ
                    </span>
                @endif

                <a href="{{ route('labeler.ocr.templates.index') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-layout-text-window-reverse"></i>
                    <span>Xem mẫu phiếu</span>
                </a>
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div class="ocr-guide-box mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-start gap-2">
                <i class="bi bi-info-circle-fill text-primary fs-5 mt-1"></i>
                <div>
                    <div class="fw-semibold">Hướng dẫn chuẩn bị bản quét trước khi tải lên</div>
                    <div class="text-muted-labeler">
                        Nên quét bằng máy scan 300 DPI hoặc ứng dụng quét tài liệu (tự cắt mép, làm phẳng); gom mỗi phiếu thành một file PDF và đặt tên theo mã phiếu (ví dụ <code>B2-017.pdf</code>) để hệ thống ghép trang chính xác hơn.
                    </div>
                </div>
            </div>
            <span class="badge badge-soft-primary px-3 py-2">Khung Phase 0 (tải lên &amp; đối soát mở ở Phase 1)</span>
        </div>

        <!-- Bộ lọc -->
        <div class="dash-card mb-4">
            <form action="{{ route('labeler.ocr.index') }}" method="GET" class="row g-2 align-items-center">
                <div class="col-lg-5 col-md-6">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" name="search" class="form-control"
                            placeholder="Tìm theo mã phiếu, địa điểm hoặc điều tra viên..."
                            value="{{ request('search') }}">
                    </div>
                </div>

                <div class="col-lg-3 col-md-6">
                    <select name="template_id" class="form-select">
                        <option value="">-- Tất cả mẫu phiếu --</option>
                        @foreach ($templates as $tpl)
                            <option value="{{ $tpl->template_id }}"
                                {{ request('template_id') === $tpl->template_id ? 'selected' : '' }}>
                                {{ strtoupper($tpl->template_id) }} · {{ $tpl->title }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="col-lg-2 col-md-6">
                    <select name="status" class="form-select">
                        <option value="">-- Tất cả trạng thái --</option>
                        @foreach ((array) __('ocr.form_statuses', [], 'vi') as $key => $label)
                            <option value="{{ $key }}" {{ request('status') === $key ? 'selected' : '' }}>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="col-lg-2 col-md-6">
                    <div class="btn-group w-100">
                        <button type="submit" class="btn btn-primary fw-semibold">
                            <i class="bi bi-funnel-fill"></i>
                            <span>Lọc</span>
                        </button>
                        <a href="{{ route('labeler.ocr.index') }}" class="btn btn-outline-secondary" title="Xóa bộ lọc">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Danh sách phiếu -->
        <div class="dash-card">
            <div class="table-responsive">
                <table class="table table-labeler table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width: 90px;">ID</th>
                            <th>Mã phiếu</th>
                            <th>Loại mẫu</th>
                            <th>Địa điểm</th>
                            <th>Điều tra viên</th>
                            <th class="text-center">Số trang</th>
                            <th>Trạng thái</th>
                            <th class="text-end">Ngày tạo</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($forms as $form)
                            @php
                                $statusLabel = __('ocr.form_statuses.' . $form->status, [], 'vi');
                                $badgeClass = 'ocr-badge-' . $form->status;
                            @endphp
                            <tr>
                                <td class="mono text-primary fw-bold">#OCR-{{ $form->id }}</td>
                                <td>
                                    <span class="fw-semibold mono">{{ $form->code ?: 'Chưa nhận mã' }}</span>
                                </td>
                                <td>
                                    <span class="badge badge-soft-primary mono">{{ strtoupper($form->template_id) }}</span>
                                    <span class="text-muted-labeler small ms-1">v{{ $form->template_version }}</span>
                                </td>
                                <td>{{ $form->location ?: '—' }}</td>
                                <td>{{ $form->surveyor ?: '—' }}</td>
                                <td class="text-center">
                                    <span class="badge badge-soft-secondary">{{ $form->pages_count }} trang</span>
                                </td>
                                <td>
                                    <span class="ocr-badge {{ $badgeClass }}">
                                        {{ $statusLabel === 'ocr.form_statuses.' . $form->status ? $form->status : $statusLabel }}
                                    </span>
                                </td>
                                <td class="text-end text-muted-labeler">
                                    {{ $form->created_at ? $form->created_at->format('d/m/Y H:i') : '—' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="empty-state">
                                    <i class="bi bi-inbox"></i>
                                    <div class="fw-semibold mb-1">Chưa có phiếu khảo sát nào</div>
                                    <div>Khi đồng bộ mẫu phiếu từ dịch vụ Python và hoàn tất luồng tải lên ở Phase 1, danh sách phiếu sẽ hiển thị tại đây.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($forms->hasPages())
                <div class="mt-3">
                    {{ $forms->links() }}
                </div>
            @endif
        </div>
    </div>
@endsection
