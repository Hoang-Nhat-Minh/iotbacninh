<?php

return [
    'module_title' => 'Số Hoá Phiếu (OCR)',

    'nav' => [
        'forms' => 'Phiếu khảo sát',
        'templates' => 'Mẫu phiếu',
        'models' => 'Mô hình OCR',
        'export' => 'Xuất dữ liệu OCR',
    ],

    'form_statuses' => [
        'pending' => 'Chờ OCR',
        'processing' => 'Đang OCR',
        'ready' => 'Đang đối soát',
        'needs_review' => 'Cần hỏi lại',
        'approved' => 'Đã duyệt',
        'error' => 'Lỗi xử lý',
    ],

    'template_kinds' => [
        'questionnaire' => 'Phiếu hỏi',
        'roster' => 'Danh sách ký nhận',
    ],

    'model_kinds' => [
        'local' => 'Local',
        'online' => 'Online',
    ],

    'providers' => [
        'mock' => 'Mô phỏng tiếng Việt (Mock)',
        'local_python' => 'Python nội bộ (VietOCR)',
        'local_openai' => 'VLM tự host (Local OpenAI API)',
        'openai_compatible' => 'OpenAI / Gemini Compatible (Online)',
        'google_vision' => 'Google Cloud Vision (Online)',
        'azure_di' => 'Azure Document Intelligence (Online)',
    ],

    'service_status' => [
        'online' => 'Dịch vụ OCR sẵn sàng',
        'offline' => 'Chưa kết nối dịch vụ OCR',
    ],
];
