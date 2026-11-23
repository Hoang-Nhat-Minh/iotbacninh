@extends('layouts.labeler')

@section('title', 'Mẫu Phiếu OCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/ocr.css') }}">
@endpush

@section('content')
    <div class="ocr-page">
        <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="page-title">
                    <i class="bi bi-layout-text-window-reverse text-primary me-2"></i>
                    Danh Sách Mẫu Phiếu (Templates)
                </h4>
                <p class="page-subtitle">
                    Các mẫu phiếu được quản lý trong dịch vụ OCR Python và đồng bộ phiên bản về Laravel.
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="ocr-status-pill {{ $serviceHealthy ? 'is-online' : 'is-offline' }}">
                    <span class="ocr-dot"></span>
                    {{ $serviceHealthy ? __('ocr.service_status.online', [], 'vi') : __('ocr.service_status.offline', [], 'vi') }}
                </span>

                @if ($canSync)
                    <form action="{{ route('labeler.ocr.templates.sync') }}" method="POST" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-primary-gradient px-3">
                            <i class="bi bi-arrow-repeat"></i>
                            <span>Đồng bộ mẫu từ dịch vụ OCR</span>
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @include('labeling.ocr.partials.alerts')

        <div class="dash-card">
            <div class="table-responsive">
                <table class="table table-labeler table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã mẫu</th>
                            <th>Phiên bản</th>
                            <th>Loại</th>
                            <th>Tên mẫu phiếu</th>
                            <th>Đối tượng</th>
                            <th class="text-center">Số trang</th>
                            <th class="text-center">Số trường</th>
                            <th class="text-end">Đồng bộ lúc</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($templates as $tpl)
                            @php
                                $fieldsCount = is_array($tpl->schema['fields'] ?? null)
                                    ? count($tpl->schema['fields'])
                                    : (is_array($tpl->schema['rows'] ?? null) ? count($tpl->schema['rows']) : 0);
                            @endphp
                            <tr>
                                <td class="mono fw-bold text-primary">{{ $tpl->template_id }}</td>
                                <td><span class="badge badge-soft-secondary mono">v{{ $tpl->version }}</span></td>
                                <td>
                                    <span class="badge {{ $tpl->kind === 'roster' ? 'badge-soft-warning' : 'badge-soft-primary' }}">
                                        {{ __('ocr.template_kinds.' . $tpl->kind, [], 'vi') }}
                                    </span>
                                </td>
                                <td class="fw-semibold">{{ $tpl->title }}</td>
                                <td class="text-muted-labeler">{{ $tpl->audience ?: '—' }}</td>
                                <td class="text-center">{{ $tpl->pages }}</td>
                                <td class="text-center">{{ $fieldsCount }}</td>
                                <td class="text-end text-muted-labeler">
                                    {{ $tpl->synced_at ? $tpl->synced_at->format('d/m/Y H:i') : '—' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="empty-state">
                                    <i class="bi bi-file-earmark-x"></i>
                                    <div class="fw-semibold mb-1">Chưa có mẫu phiếu nào được đồng bộ</div>
                                    <div>Quản trị viên bấm "Đồng bộ mẫu từ dịch vụ OCR" hoặc chạy lệnh <code>php artisan ocr:sync-templates</code> sau khi dịch vụ Python sẵn sàng.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
