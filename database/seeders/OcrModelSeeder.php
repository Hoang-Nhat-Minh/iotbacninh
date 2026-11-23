<?php

namespace Database\Seeders;

use App\Models\Labeling\Ocr\LabelOcrModel;
use Illuminate\Database\Seeder;

class OcrModelSeeder extends Seeder
{
    /**
     * Khởi tạo sẵn các mô hình OCR mặc định (mock bật sẵn, các provider khác ở trạng thái tắt).
     */
    public function run(): void
    {
        $models = [
            [
                'name' => 'Mock OCR Tiếng Việt (Local)',
                'kind' => 'local',
                'provider' => 'mock',
                'config' => [
                    'simulate_low_conf' => true,
                    'mode' => 'demo',
                ],
                'enabled' => true,
                'rate_limit_per_min' => null,
            ],
            [
                'name' => 'VietOCR Local Python',
                'kind' => 'local',
                'provider' => 'local_python',
                'config' => [
                    'class_path' => 'app.ocr.providers.vietocr:VietOCRProvider',
                    'device' => 'cpu',
                ],
                'enabled' => false,
                'rate_limit_per_min' => null,
            ],
            [
                'name' => 'Local VLM (OpenAI Compatible)',
                'kind' => 'local',
                'provider' => 'local_openai',
                'config' => [
                    'endpoint' => 'http://127.0.0.1:8000/v1',
                    'model' => 'Qwen/Qwen2.5-VL-7B-Instruct',
                    'temperature' => 0.0,
                    'system_prompt' => 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.',
                ],
                'enabled' => false,
                'rate_limit_per_min' => null,
            ],
            [
                'name' => 'OpenAI / Gemini Compatible (Online)',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'config' => [
                    'endpoint' => 'https://api.openai.com/v1',
                    'model' => 'gpt-4o-mini',
                    'temperature' => 0.0,
                    'system_prompt' => 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.',
                ],
                'enabled' => false,
                'rate_limit_per_min' => 60,
            ],
            [
                'name' => 'Google Cloud Vision (Online)',
                'kind' => 'online',
                'provider' => 'google_vision',
                'config' => [
                    'feature' => 'DOCUMENT_TEXT_DETECTION',
                    'language_hints' => ['vi'],
                ],
                'enabled' => false,
                'rate_limit_per_min' => 60,
            ],
            [
                'name' => 'Azure Document Intelligence (Online)',
                'kind' => 'online',
                'provider' => 'azure_di',
                'config' => [
                    'endpoint' => '',
                    'model_id' => 'prebuilt-read',
                    'locale' => 'vi-VN',
                ],
                'enabled' => false,
                'rate_limit_per_min' => 60,
            ],
        ];

        foreach ($models as $item) {
            LabelOcrModel::firstOrCreate(
                ['name' => $item['name']],
                [
                    'kind' => $item['kind'],
                    'provider' => $item['provider'],
                    'config' => $item['config'],
                    'secret' => null,
                    'enabled' => $item['enabled'],
                    'fallback_model_id' => null,
                    'rate_limit_per_min' => $item['rate_limit_per_min'],
                ]
            );
        }
    }
}
