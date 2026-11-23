@extends('layouts.labeler')

@section('title', 'Quản Lý Mô Hình OCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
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
                <span class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }}">
                    <span class="ocr-dot"></span>
                    {{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}
                </span>

                <span class="badge {{ $allowOnline ? 'badge-soft-warning' : 'badge-soft-secondary' }} px-3 py-2">
                    <i class="bi bi-globe2 me-1"></i>
                    Cho phép dùng mô hình Online: {{ $allowOnline ? 'Đang bật' : 'Đang tắt' }}
                </span>
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div class="alert alert-info d-flex align-items-center gap-2 mb-4" role="alert">
            <i class="bi bi-shield-lock-fill fs-5"></i>
            <div>
                API key của mô hình được mã hoá trong cơ sở dữ liệu bằng <code>APP_KEY</code> và không bao giờ trả nguyên văn về trình duyệt. Các trường <code>pii: true</code> luôn bị chặn gửi ra mô hình Online.
            </div>
        </div>

        <div class="dash-card">
            <div class="table-responsive">
                <table class="table table-labeler table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Tên mô hình</th>
                            <th>Nhóm</th>
                            <th>Loại provider</th>
                            <th>API Key</th>
                            <th>Giới hạn/phút</th>
                            <th class="text-center">Lượt gọi hôm nay</th>
                            <th>Trạng thái</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($models as $model)
                            @php
                                $usage = $todayUsage->get($model->id);
                            @endphp
                            <tr>
                                <td class="fw-semibold">{{ $model->name }}</td>
                                <td>
                                    @if ($model->kind === 'online')
                                        <span class="badge badge-soft-warning">
                                            <i class="bi bi-cloud-arrow-up me-1"></i>Online
                                        </span>
                                    @else
                                        <span class="badge badge-soft-success">
                                            <i class="bi bi-hdd-rack me-1"></i>Local
                                        </span>
                                    @endif
                                </td>
                                <td class="mono">{{ $model->provider }}</td>
                                <td class="mono text-muted-labeler">{{ $model->masked_secret ?: 'Chưa thiết lập' }}</td>
                                <td>{{ $model->rate_limit_per_min ? $model->rate_limit_per_min . ' req/phút' : 'Không giới hạn' }}</td>
                                <td class="text-center">
                                    <span class="badge badge-soft-primary">{{ $usage?->calls ?? 0 }} lượt / {{ $usage?->images ?? 0 }} ảnh</span>
                                </td>
                                <td>
                                    @if ($model->enabled)
                                        <span class="ocr-badge ocr-badge-approved">Đang bật</span>
                                    @else
                                        <span class="ocr-badge ocr-badge-pending">Đang tắt</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="empty-state">
                                    <i class="bi bi-cpu"></i>
                                    <div class="fw-semibold mb-1">Chưa có mô hình OCR nào được khởi tạo</div>
                                    <div>Chạy seeder <code>php artisan db:seed --class=OcrModelSeeder</code> để tạo cấu hình mẫu ban đầu.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
