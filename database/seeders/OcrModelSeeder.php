<?php

namespace Database\Seeders;

use App\Models\Labeling\Ocr\LabelOcrModel;
use Illuminate\Database\Seeder;

class OcrModelSeeder extends Seeder
{
    /**
     * Khởi tạo sẵn 3 mô hình OCR tinh gọn:
     * - PaddleOCR-VL (Local OpenAI Schema) bật sẵn cho luồng nội bộ/offline
     * - Gemini 3.8 Flash (Online)
     * - LlamaParse (Online)
     * Đồng thời dọn bỏ các provider cũ không còn dùng nếu chưa cấu hình API key.
     */
    public function run(): void
    {
        LabelOcrModel::query()
            ->whereIn('provider', ['mock', 'local_python', 'google_vision', 'azure_di'])
            ->delete();
        LabelOcrModel::query()
            ->whereIn('name', ['OpenAI / Gemini Compatible (Online)', 'Local VLM (OpenAI Compatible)'])
            ->whereNull('secret')
            ->delete();

        $models = [
            [
                'name' => 'PaddleOCR-VL (Local OpenAI Schema)',
                'kind' => 'local',
                'provider' => 'local_openai',
                'config' => [
                    'endpoint' => 'http://127.0.0.1:8000/v1',
                    'model' => 'PaddleOCR-VL',
                    'temperature' => 0.0,
                    'system_prompt' => 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.',
                ],
                'enabled' => true,
                'rate_limit_per_min' => null,
            ],
            [
                'name' => 'Gemini 3.8 Flash (Online)',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'config' => [
                    'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                    'model' => 'gemini-3.8-flash',
                    'temperature' => 0.0,
                    'system_prompt' => 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.',
                ],
                'enabled' => false,
                'rate_limit_per_min' => 30,
            ],
            [
                'name' => 'LlamaParse (Online)',
                'kind' => 'online',
                'provider' => 'llamaparse',
                'config' => [
                    'endpoint' => 'https://api.cloud.llamaindex.ai',
                    'tier' => 'agentic',
                    'language' => 'vi',
                    'result_type' => 'markdown',
                    'system_prompt' => 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.',
                ],
                'enabled' => false,
                'rate_limit_per_min' => 30,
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
