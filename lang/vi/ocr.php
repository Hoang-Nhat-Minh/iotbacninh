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
        'freeform' => 'OCR tự do',
    ],

    'model_kinds' => [
        'local' => 'Local',
        'online' => 'Online',
    ],

    'providers' => [
        'llamaparse' => 'LlamaParse (Online)',
        'openai_compatible' => 'Gemini / OpenAI Schema (Online)',
        'local_openai' => 'PaddleOCR-VL / LLM OCR (Local OpenAI Schema)',
    ],

    'service_status' => [
        'online' => 'Dịch vụ OCR sẵn sàng',
        'offline' => 'Chưa kết nối dịch vụ OCR',
    ],
];
