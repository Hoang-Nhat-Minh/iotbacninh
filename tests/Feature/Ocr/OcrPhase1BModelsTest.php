<?php

namespace Tests\Feature\Ocr;

use App\Jobs\Ocr\ProcessOcrPage;
use App\Models\Account\Role;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use Database\Seeders\OcrModelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OcrPhase1BModelsTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $slug, string $name, string $phoneSuffix): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $name]);

        return User::create([
            'role_id' => $role->id,
            'username' => "{$slug}_{$phoneSuffix}",
            'name' => $name,
            'phone' => "092000{$phoneSuffix}",
            'email' => "{$slug}_{$phoneSuffix}@example.com",
            'password' => bcrypt('secret123'),
            'status' => 'active',
        ]);
    }

    private function samplePngBytes(): string
    {
        $img = imagecreatetruecolor(200, 280);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, 199, 279, $white);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    private function seedB1Template(): LabelOcrTemplate
    {
        return LabelOcrTemplate::create([
            'template_id' => 'b1',
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => 'Phiếu thu thập tri thức B1',
            'audience' => 'Người trồng vải',
            'pages' => 7,
            'schema' => [
                'template_id' => 'b1',
                'version' => '1.0',
                'kind' => 'questionnaire',
                'pages' => 7,
                'fields' => [
                    [
                        'id' => 'c01.ho_ten',
                        'page' => 1,
                        'section' => 'A',
                        'question' => 'Câu 1',
                        'label' => 'Họ và tên',
                        'type' => 'text_line',
                        'pii' => true,
                        'bbox' => [200, 300, 400, 44],
                    ],
                    [
                        'id' => 'c09.tra_loi',
                        'page' => 2,
                        'section' => 'I',
                        'question' => 'Câu 9',
                        'label' => 'Dấu hiệu đầu tiên của bệnh sương mai?',
                        'type' => 'text_block',
                        'verbatim' => true,
                        'pii' => false,
                        'bbox' => [120, 400, 900, 140],
                    ],
                ],
            ],
        ]);
    }

    private function multipartJsonField(HttpClientRequest $req, string $fieldName): mixed
    {
        $data = $req->data();
        if (array_is_list($data)) {
            foreach ($data as $part) {
                if (is_array($part) && ($part['name'] ?? null) === $fieldName) {
                    $raw = $part['contents'] ?? null;

                    return is_string($raw) ? json_decode($raw, true) : $raw;
                }
            }
        }

        return $data[$fieldName] ?? null;
    }

    public function test_admin_can_crud_online_gemini_model_and_secret_is_encrypted_and_masked(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3001');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '3002');

        // Manager không truy cập được trang mô hình OCR
        $this->actingAs($manager)->get('/labeler/ocr/models')->assertRedirect();

        $fakeApiKey = 'AIzaSyDemoGeminiSecretKey9876';

        $createRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/models', [
                'name' => 'Gemini 3.8 Custom',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model_name' => 'gemini-3.8-flash',
                'temperature' => 0.0,
                'system_prompt' => 'Chép lại nguyên văn.',
                'secret' => $fakeApiKey,
                'rate_limit_per_min' => 30,
                'enabled' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('model.masked_secret', '••••9876')
            ->assertJsonMissing(['secret' => $fakeApiKey]);

        $modelId = (int) $createRes->json('model.id');
        $rawDbSecret = DB::table('label_ocr_models')->where('id', $modelId)->value('secret');
        $this->assertNotSame($fakeApiKey, $rawDbSecret);

        // Không trả secret ra HTML trang quản lý
        $this->actingAs($admin)
            ->get('/labeler/ocr/models')
            ->assertOk()
            ->assertSee('Gemini 3.8 Custom')
            ->assertSee('9876')
            ->assertDontSee($fakeApiKey);

        // Sửa giữ nguyên API key nếu để trống secret
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$modelId}", [
                'name' => 'Gemini 3.8 Custom V2',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model_name' => 'gemini-3.8-flash',
                'rate_limit_per_min' => 45,
                'enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('model.masked_secret', '••••9876');

        $this->assertSame($fakeApiKey, LabelOcrModel::findOrFail($modelId)->secret);

        // Bật công tắc cho phép dùng mô hình Online
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])
            ->assertOk()
            ->assertJsonPath('allow_online_models', true);

        // Xóa mô hình vừa tạo
        $this->actingAs($admin)
            ->deleteJson("/labeler/ocr/models/{$modelId}")
            ->assertOk();

        $this->assertDatabaseMissing('label_ocr_models', ['id' => $modelId]);
    }

    public function test_admin_can_test_model_and_usage_is_recorded(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $admin = $this->createUserWithRole('admin', 'Quản trị', '3003');

        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();

        // Khi chưa có API key -> chặn thử nghiệm
        $img = UploadedFile::fake()->image('crop.png', 200, 60);
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/models/{$gemini->id}/test", ['file' => $img])
            ->assertStatus(422);

        // Khi đã có API key và được bật -> dùng trực tiếp ngay (không cần công tắc Online tổng)
        $gemini->update(['secret' => 'AIzaSyTestKey1234', 'enabled' => true]);

        Http::fake([
            '*/v1/models/test' => Http::response([
                'text' => 'Chùm hoa bị thâm đen',
                'conf' => null,
                'words' => [],
                'latency_ms' => 310,
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/models/{$gemini->id}/test", ['file' => $img])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('text', 'Chùm hoa bị thâm đen')
            ->assertJsonPath('latency_ms', 310);

        $this->assertDatabaseHas('label_ocr_usage', [
            'model_id' => $gemini->id,
            'calls' => 1,
            'images' => 1,
        ]);
    }

    public function test_reocr_sends_all_fields_to_online_by_default_and_respects_optional_pii_block(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3004');
        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();
        $gemini->update(['secret' => 'AIzaSyLiveKey5678', 'enabled' => true]);
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0500',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        Storage::disk('ocr')->put('aligned/b1_p1.png', $this->samplePngBytes());
        Storage::disk('ocr')->put('aligned/b1_p2.png', $this->samplePngBytes());

        LabelOcrPage::create(['form_id' => $form->id, 'page_no' => 1, 'original_path' => 'aligned/b1_p1.png', 'aligned_path' => 'aligned/b1_p1.png', 'status' => 'ready']);
        LabelOcrPage::create(['form_id' => $form->id, 'page_no' => 2, 'original_path' => 'aligned/b1_p2.png', 'aligned_path' => 'aligned/b1_p2.png', 'status' => 'ready']);

        $piiField = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c01.ho_ten',
            'page_no' => 1,
            'value' => 'Nguyễn Văn A',
            'ocr_text' => 'Nguyễn Văn A',
            'status' => 'pending',
        ]);
        $nonPiiField = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Moc trang',
            'ocr_text' => 'Moc trang',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/v1/ocr' => function (HttpClientRequest $req) {
                $cfg = $this->multipartJsonField($req, 'model_config');
                $items = $this->multipartJsonField($req, 'items') ?? [];
                $keys = collect($items)->pluck('field_key')->all();

                $results = [];
                foreach ($keys as $k) {
                    if ($k === 'c01.ho_ten') {
                        $results[] = [
                            'field_key' => 'c01.ho_ten',
                            'text' => ($cfg['kind'] ?? '') === 'online' ? 'Trần Thị Hoàng' : 'Nguyễn Văn An',
                            'conf' => null,
                            'words' => [],
                            'latency_ms' => 120,
                        ];
                    } else {
                        $results[] = [
                            'field_key' => $k,
                            'text' => 'Mốc trắng đầu cành',
                            'conf' => null,
                            'words' => [],
                            'latency_ms' => 220,
                        ];
                    }
                }

                return Http::response([
                    'results' => $results,
                    'usage' => ['calls' => 1, 'images' => 1],
                ], 200);
            },
        ]);

        // Mặc định (OCR_BLOCK_PII_ONLINE=false): gửi đủ cả Họ tên lẫn câu trả lời lên mô hình Online
        config(['services.ocr.block_pii_online' => false]);
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'form',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('updated_count', 2)
            ->assertJsonPath('pii_redirected_count', 0);

        $this->assertSame('Trần Thị Hoàng', $piiField->fresh()->value);
        $this->assertSame($gemini->id, $piiField->fresh()->ocr_model_id);
        $this->assertSame('Mốc trắng đầu cành', $nonPiiField->fresh()->value);

        // Khi bật tùy chọn OCR_BLOCK_PII_ONLINE=true -> tự chuyển riêng trường PII về Local
        config(['services.ocr.block_pii_online' => true]);
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'form',
            ])
            ->assertOk()
            ->assertJsonPath('pii_redirected_count', 1);

        $this->assertSame('Nguyễn Văn An', $piiField->fresh()->value);
        $this->assertNotSame($gemini->id, $piiField->fresh()->ocr_model_id);
    }

    public function test_reocr_does_not_overwrite_human_edited_field_and_creates_suggestion(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3005');
        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();
        $gemini->update(['secret' => 'AIzaSyEditKey9999', 'enabled' => true]);
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0501',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        Storage::disk('ocr')->put('aligned/b1_p2.png', $this->samplePngBytes());
        LabelOcrPage::create(['form_id' => $form->id, 'page_no' => 2, 'original_path' => 'aligned/b1_p2.png', 'aligned_path' => 'aligned/b1_p2.png', 'status' => 'ready']);

        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Bản người đã sửa chuẩn',
            'ocr_text' => 'Bản cũ',
            'status' => 'edited',
        ]);
        LabelOcrFieldEvent::create([
            'field_id' => $field->id,
            'user_id' => $admin->id,
            'action' => 'edit',
            'old_value' => 'Bản cũ',
            'new_value' => 'Bản người đã sửa chuẩn',
        ]);

        Http::fake([
            '*/v1/ocr' => Http::response([
                'results' => [[
                    'field_key' => 'c09.tra_loi',
                    'text' => 'Bản Gemini đọc mới',
                    'conf' => null,
                    'words' => [],
                    'latency_ms' => 180,
                ]],
                'usage' => ['calls' => 1, 'images' => 1],
            ], 200),
        ]);

        $reocrRes = $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'field_ids' => [$field->id],
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 0)
            ->assertJsonPath('suggestion_count', 1)
            ->assertJsonPath('suggestions.0.text', 'Bản Gemini đọc mới');

        // Giá trị người đã sửa KHÔNG bị ghi đè
        $this->assertSame('Bản người đã sửa chuẩn', $field->fresh()->value);

        // /data trả latest_suggestion
        $resultId = (int) $reocrRes->json('suggestions.0.result_id');
        $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.value', 'Bản người đã sửa chuẩn')
            ->assertJsonPath('fields.0.latest_suggestion.id', $resultId)
            ->assertJsonPath('fields.0.latest_suggestion.text', 'Bản Gemini đọc mới');

        // Bấm "Dùng bản này" -> áp dụng kết quả gợi ý
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/fields/{$field->id}/apply-result/{$resultId}")
            ->assertOk()
            ->assertJsonPath('field.value', 'Bản Gemini đọc mới');

        $this->assertSame('Bản Gemini đọc mới', $field->fresh()->value);
    }

    public function test_llamaparse_reocr_refreshes_matching_approved_text_on_the_aligned_scan(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();
        $admin = $this->createUserWithRole('admin', 'Quản trị', '3051');
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();
        $model = LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $model->update(['secret' => 'qa-key', 'enabled' => true]);

        $form = LabelOcrForm::create([
            'template_id' => 'b1', 'template_version' => '1.0', 'code' => 'QA-BOX',
            'status' => 'ready', 'created_by' => $admin->id,
        ]);
        foreach (['source.png', 'deskewed.png'] as $name) {
            Storage::disk('ocr')->put($name, $this->samplePngBytes());
        }
        LabelOcrPage::create([
            'form_id' => $form->id, 'page_no' => 2, 'status' => 'ready',
            'original_path' => 'source.png', 'aligned_path' => 'deskewed.png',
        ]);
        $field = LabelOcrField::create([
            'form_id' => $form->id, 'field_key' => 'c09.tra_loi', 'page_no' => 2,
            'value' => 'Đỏ', 'status' => 'approved', 'ocr_model_id' => $model->id,
        ]);
        $word = ['text' => 'Đỏ', 'start' => 0, 'bbox_norm' => [0.2, 0.1, 0.1, 0.02], 'grounding' => 'word'];
        Http::fake(['*/v1/ocr' => function (HttpClientRequest $request) use ($field, $word) {
            $this->assertStringContainsString('filename="deskewed.png"', $request->body());
            return Http::response([
                'results' => [['field_key' => $field->field_key, 'text' => 'Đỏ', 'words' => [$word]]],
            ]);
        }]);
        $this->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
            'scope' => 'field', 'model_id' => $model->id, 'field_ids' => [$field->id],
        ])->assertOk();
        $field->refresh();
        $this->assertSame('approved', $field->status);
        $this->assertSame('Đỏ', $field->value);
        $this->assertEquals(array_merge($word, ['variant' => 'aligned']), $field->words[0]);
    }

    public function test_llamaparse_crud_test_and_side_by_side_comparison_with_gemini(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.llama_cloud_api_key' => '']);
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3006');
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        // Tạo cấu hình LlamaParse mới & xác nhận mã hoá key + config tier/language/result_type
        $fakeLlamaKey = 'llx-DemoLlamaCloudSecretKey4321';
        $createRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/models', [
                'name' => 'LlamaParse Agentic Custom',
                'kind' => 'online',
                'provider' => 'llamaparse',
                'endpoint' => 'https://api.cloud.llamaindex.ai',
                'model_name' => 'agentic',
                'language' => 'vi',
                'result_type' => 'markdown',
                'system_prompt' => 'Giữ nguyên chữ viết tay tiếng Việt.',
                'secret' => $fakeLlamaKey,
                'rate_limit_per_min' => 30,
                'enabled' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('model.provider', 'llamaparse')
            ->assertJsonPath('model.config.tier', 'agentic')
            ->assertJsonPath('model.config.language', 'vi')
            ->assertJsonPath('model.masked_secret', '••••4321');

        $llamaId = (int) $createRes->json('model.id');
        $rawSecret = DB::table('label_ocr_models')->where('id', $llamaId)->value('secret');
        $this->assertNotSame($fakeLlamaKey, $rawSecret);

        // Model seeded sẵn LlamaParse (Online) chưa có API key -> chặn test 422
        $seededLlama = LabelOcrModel::where('name', 'LlamaParse (Online)')->firstOrFail();
        $img = UploadedFile::fake()->image('crop_llama.png', 200, 60);
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/models/{$seededLlama->id}/test", ['file' => $img])
            ->assertStatus(422);

        // Chạy thử LlamaParse đã có key -> gửi provider=llamaparse sang ocr_service
        Http::fake([
            '*/v1/models/test' => function (HttpClientRequest $req) {
                $cfg = $this->multipartJsonField($req, 'model_config');
                $this->assertSame('llamaparse', $cfg['provider'] ?? null);
                $this->assertSame('agentic', $cfg['config']['tier'] ?? null);

                return Http::response([
                    'text' => 'Lớp mốc trắng phủ kín chùm hoa',
                    'conf' => null,
                    'words' => [],
                    'latency_ms' => 1450,
                ], 200);
            },
            '*/v1/ocr' => function (HttpClientRequest $req) {
                $cfg = $this->multipartJsonField($req, 'model_config');
                $items = $this->multipartJsonField($req, 'items') ?? [];
                $keys = collect($items)->pluck('field_key')->all();

                if (($cfg['kind'] ?? '') === 'online') {
                    $this->assertNotContains('c01.ho_ten', $keys);
                }

                if (($cfg['provider'] ?? '') === 'llamaparse') {
                    return Http::response([
                        'results' => [[
                            'field_key' => 'c09.tra_loi',
                            'text' => 'LlamaParse đọc: Mốc trắng như bụi phấn',
                            'conf' => null,
                            'words' => [],
                            'latency_ms' => 1800,
                        ]],
                        'usage' => ['calls' => 1, 'images' => 1],
                    ], 200);
                }

                return Http::response([
                    'results' => [[
                        'field_key' => 'c09.tra_loi',
                        'text' => 'Gemini đọc: Mốc trắng như bụi',
                        'conf' => null,
                        'words' => [],
                        'latency_ms' => 350,
                    ]],
                    'usage' => ['calls' => 1, 'images' => 1],
                ], 200);
            },
        ]);

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/models/{$llamaId}/test", ['file' => $img])
            ->assertOk()
            ->assertJsonPath('text', 'Lớp mốc trắng phủ kín chùm hoa')
            ->assertJsonPath('latency_ms', 1450);

        // Chạy OCR lại cùng 1 trường bằng Gemini rồi LlamaParse -> /data trả cả 2 kết quả trong model_results để so sánh
        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();
        $gemini->update(['secret' => 'AIzaSyCmpKey1111', 'enabled' => true]);

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0502',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        Storage::disk('ocr')->put('aligned/b1_cmp_p2.png', $this->samplePngBytes());
        LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 2,
            'original_path' => 'aligned/b1_cmp_p2.png',
            'aligned_path' => 'aligned/b1_cmp_p2.png',
            'status' => 'ready',
        ]);
        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Ban dau',
            'ocr_text' => 'Ban dau',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'field_ids' => [$field->id],
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $llamaId,
                'scope' => 'field',
                'field_ids' => [$field->id],
            ])
            ->assertOk();

        $dataRes = $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.value', 'LlamaParse đọc: Mốc trắng như bụi phấn')
            ->assertJsonCount(2, 'fields.0.model_results')
            ->assertJsonPath('fields.0.model_results.0.provider', 'llamaparse')
            ->assertJsonPath('fields.0.model_results.1.provider', 'openai_compatible');

        // Chọn quay lại bản của Gemini bằng nút "Dùng bản này"
        $geminiResultId = (int) $dataRes->json('fields.0.model_results.1.id');
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/fields/{$field->id}/apply-result/{$geminiResultId}")
            ->assertOk()
            ->assertJsonPath('field.value', 'Gemini đọc: Mốc trắng như bụi');
    }

    public function test_admin_can_check_ocr_service_health_and_verify_model_connection_before_and_after_saving(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.llama_cloud_api_key' => '']);
        $this->seed(OcrModelSeeder::class);

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3007');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '3008');

        // 1. Manager không truy cập được endpoints health / verify
        $this->actingAs($manager)->getJson('/labeler/ocr/models/health')->assertForbidden();
        $this->actingAs($manager)->postJson('/labeler/ocr/models/verify', ['provider' => 'local_openai'])->assertForbidden();

        $draftSecret = 'llx-DraftVerifySecretKey9999';
        $savedSecret = 'AIzaSySavedVerifySecret7777';
        $serviceOnline = true;

        Http::fake([
            '*/v1/health' => function () use (&$serviceOnline) {
                if (! $serviceOnline) {
                    throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
                }

                return Http::response(['ok' => true, 'version' => '1.3-aligned-wholepage', 'llama_sdk' => true], 200);
            },
            '*/v1/models/verify' => function (HttpClientRequest $req) use ($draftSecret, $savedSecret) {
                $body = json_decode($req->body(), true);
                $cfg = $body['model_config'] ?? [];
                $provider = $cfg['provider'] ?? null;

                if ($provider === 'llamaparse') {
                    $this->assertSame($draftSecret, $cfg['secret'] ?? null);
                    $this->assertSame('agentic', $cfg['config']['tier'] ?? null);

                    return Http::response([
                        'ok' => true,
                        'latency_ms' => 240,
                        'projects_count' => 1,
                        'message' => 'API key LlamaCloud hợp lệ (kết nối thành công, 1 project). (tier: agentic)',
                    ], 200);
                }

                $this->assertSame('openai_compatible', $provider);
                $this->assertSame($savedSecret, $cfg['secret'] ?? null);

                return Http::response([
                    'ok' => true,
                    'latency_ms' => 190,
                    'message' => "Kết nối thành công tới model 'gemini-3.8-flash'.",
                ], 200);
            },
        ]);

        // 2. Kiểm tra health endpoint khi service online & khi lỗi kết nối
        $this->actingAs($admin)
            ->getJson('/labeler/ocr/models/health')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('detail.version', '1.3-aligned-wholepage');

        $serviceOnline = false;
        $this->actingAs($admin)
            ->getJson('/labeler/ocr/models/health')
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonStructure(['ok', 'base_url', 'error']);

        // 3. Verify bản nháp LlamaParse chưa lưu + kiểm tra không lộ secret
        $serviceOnline = true;
        $draftRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/verify', [
                'kind' => 'online',
                'provider' => 'llamaparse',
                'endpoint' => 'https://api.cloud.llamaindex.ai',
                'model_name' => 'agentic',
                'language' => 'vi',
                'result_type' => 'markdown',
                'secret' => $draftSecret,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('service.ok', true)
            ->assertJsonPath('model.ok', true);

        $this->assertStringNotContainsString($draftSecret, (string) $draftRes->getContent());

        // 4. Verify model đã lưu bằng model_id mà không cần gửi lại secret
        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();
        $gemini->update(['secret' => $savedSecret, 'enabled' => true]);

        $savedRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/verify', [
                'model_id' => $gemini->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('model.ok', true);

        $this->assertStringNotContainsString($savedSecret, (string) $savedRes->getContent());

        // 5. Khi dịch vụ OCR nội bộ không kết nối được -> báo lỗi bước 1 và bỏ qua bước 2 (skipped=true)
        $serviceOnline = false;
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/verify', [
                'model_id' => $gemini->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('service.ok', false)
            ->assertJsonPath('model.ok', false)
            ->assertJsonPath('model.skipped', true);
    }

    public function test_reocr_supports_manual_region_crop_on_original_or_aligned_and_sends_field_metadata(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3009');
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        $gemini = LabelOcrModel::where('name', 'Gemini 3.8 Flash (Online)')->firstOrFail();
        $gemini->update(['secret' => 'AIzaSyRegionCropTest9999', 'enabled' => true]);

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0509',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        Storage::disk('ocr')->put('originals/b1_reg_orig_p2.png', $this->samplePngBytes());
        Storage::disk('ocr')->put('aligned/b1_reg_aligned_p2.png', $this->samplePngBytes());

        LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 2,
            'original_path' => 'uploads/source_doc.pdf',
            'aligned_path' => 'aligned/b1_reg_aligned_p2.png',
            'status' => 'ready',
            'meta' => [
                'original_png_path' => 'originals/b1_reg_orig_p2.png',
            ],
        ]);

        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Bản cũ người sửa',
            'ocr_text' => 'Ban cu',
            'status' => 'edited',
        ]);
        LabelOcrFieldEvent::create([
            'field_id' => $field->id,
            'user_id' => $admin->id,
            'action' => 'edit',
            'old_value' => 'Ban cu',
            'new_value' => 'Bản cũ người sửa',
        ]);

        // Vùng khoanh quá nhỏ (< 4px) phải bị từ chối 422
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'page_no' => 2,
                'field_ids' => [$field->id],
                'variant' => 'original',
                'region' => [10, 10, 2, 2],
            ])
            ->assertStatus(422);

        $phase = 'original_region';
        $capturedFilename = '';
        $capturedItems = [];

        Http::fake([
            '*/v1/ocr' => function (HttpClientRequest $req) use (&$phase, &$capturedFilename, &$capturedItems) {
                $body = $req->body();
                if (preg_match('/name="image"; filename="([^"]+)"/', $body, $m)) {
                    $capturedFilename = $m[1];
                }
                $capturedItems = $this->multipartJsonField($req, 'items') ?? [];

                $text = match ($phase) {
                    'original_region' => 'Chữ đọc từ vùng khoanh ảnh gốc',
                    'aligned_empty' => '',
                    default => 'Bản gợi ý nguyên trang mới',
                };

                return Http::response([
                    'results' => [[
                        'field_key' => 'c09.tra_loi',
                        'text' => $text,
                        'conf' => null,
                        'words' => [],
                        'latency_ms' => 120,
                    ]],
                    'usage' => ['calls' => 1, 'images' => 1],
                ], 200);
            },
        ]);

        // Case A: Khoanh vùng trên Ảnh gốc -> gửi originals/b1_reg_p2.png & ghi thẳng vào trường
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'page_no' => 2,
                'field_ids' => [$field->id],
                'variant' => 'original',
                'region' => [120, 340, 500, 90],
                'image_width' => 1654,
                'image_height' => 2339,
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 1)
            ->assertJsonPath('empty_region_result', false);

        $this->assertSame('b1_reg_orig_p2.png', $capturedFilename);
        $this->assertSame('manual_region', $capturedItems[0]['crop_mode'] ?? null);
        $this->assertEquals([120, 340, 500, 90], $capturedItems[0]['region'] ?? null);
        $this->assertEquals([1654, 2339], $capturedItems[0]['region_image_size'] ?? null);
        $this->assertArrayHasKey('question', $capturedItems[0]);
        $this->assertArrayHasKey('label', $capturedItems[0]);
        $this->assertSame('Chữ đọc từ vùng khoanh ảnh gốc', $field->fresh()->value);

        $manualEvent = LabelOcrFieldEvent::where('field_id', $field->id)
            ->where('action', 'ocr')
            ->latest('id')
            ->first();
        $this->assertNotNull($manualEvent);
        $this->assertTrue((bool) ($manualEvent->meta['manual_region'] ?? false));
        $this->assertSame('original', $manualEvent->meta['variant'] ?? null);

        // Case B: Khoanh vùng trên Ảnh đã căn -> gửi aligned/b1_reg_aligned_p2.png; nếu OCR trả rỗng -> KHÔNG ghi đè xóa trắng giá trị đang có
        $phase = 'aligned_empty';
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'page_no' => 2,
                'field_ids' => [$field->id],
                'variant' => 'aligned',
                'region' => [100, 300, 420, 80],
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 0)
            ->assertJsonPath('empty_region_result', true);

        $this->assertSame('b1_reg_aligned_p2.png', $capturedFilename);
        $this->assertSame('Chữ đọc từ vùng khoanh ảnh gốc', $field->fresh()->value);

        // Case C: OCR lại 1 trường bình thường (không region) -> gửi question/label, KHÔNG gắn manual_region & vẫn giữ gợi ý không ghi đè
        $phase = 'normal_single';
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $gemini->id,
                'scope' => 'field',
                'field_ids' => [$field->id],
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 0)
            ->assertJsonPath('suggestion_count', 1);

        $this->assertArrayHasKey('question', $capturedItems[0]);
        $this->assertArrayHasKey('label', $capturedItems[0]);
        $this->assertArrayNotHasKey('region', $capturedItems[0]);
        $this->assertArrayNotHasKey('crop_mode', $capturedItems[0]);
    }

    public function test_manual_region_reocr_moves_field_to_the_page_it_was_drawn_on(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3011');
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        $llama = LabelOcrModel::where('name', 'LlamaParse (Online)')->firstOrFail();
        $llama->update(['secret' => 'llx-RegionMovesPage9999', 'enabled' => true]);

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0511',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        // Bảng bị ngắt trang: ô nằm trên trang 5 nhưng lúc quét cả phiếu bị gán nhầm vào trang 4
        $pages = [];
        foreach ([4, 5] as $pageNo) {
            Storage::disk('ocr')->put("aligned/b1_split_p{$pageNo}.png", $this->samplePngBytes());
            $pages[$pageNo] = LabelOcrPage::create([
                'form_id' => $form->id,
                'page_no' => $pageNo,
                'original_path' => 'uploads/split_table.pdf',
                'aligned_path' => "aligned/b1_split_p{$pageNo}.png",
                'status' => 'ready',
                'meta' => $pageNo === 4 ? [
                    'is_real_scan' => true,
                    'bbox_source' => 'scan',
                    'field_bboxes' => [
                        'c09.tra_loi' => [0.2, 0.9, 0.4, 0.03],
                        'c10.tra_loi' => [0.2, 0.8, 0.4, 0.03],
                    ],
                ] : ['is_real_scan' => true],
            ]);
        }

        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 4,
            'value' => 'Nội dung cũ',
            'ocr_text' => 'Nội dung cũ',
            'status' => 'pending',
        ]);
        $sibling = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c10.tra_loi',
            'page_no' => 4,
            'value' => 'Ô cùng bảng ở trang 4',
            'ocr_text' => 'Ô cùng bảng ở trang 4',
            'status' => 'pending',
        ]);

        $ocrText = '';
        $capturedFilename = '';
        Http::fake([
            '*/v1/ocr' => function (HttpClientRequest $req) use (&$ocrText, &$capturedFilename) {
                if (preg_match('/name="image"; filename="([^"]+)"/', $req->body(), $m)) {
                    $capturedFilename = $m[1];
                }

                return Http::response([
                    'results' => [[
                        'field_key' => 'c09.tra_loi',
                        'text' => $ocrText,
                        'conf' => null,
                        'bbox_norm' => [0.21, 0.13, 0.4, 0.03],
                        'words' => [],
                        'latency_ms' => 90,
                    ]],
                    'usage' => ['calls' => 1, 'images' => 1],
                ], 200);
            },
        ]);
        $drawOnPage5 = fn () => $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $llama->id,
                'scope' => 'field',
                'page_no' => 5,
                'field_ids' => [$field->id],
                'variant' => 'aligned',
                'region' => [340, 310, 660, 70],
                'image_width' => 1654,
                'image_height' => 2339,
            ])
            ->assertOk();

        // Vùng khoanh không ra chữ -> giữ nguyên cả nội dung lẫn trang của trường
        $drawOnPage5()->assertJsonPath('empty_region_result', true);
        $this->assertSame(4, $field->fresh()->page_no);
        $this->assertSame('Nội dung cũ', $field->fresh()->value);

        // Có chữ -> trường chuyển hẳn sang trang vừa khoanh, khung cũ ở trang 4 được gỡ
        $ocrText = 'Ck 1,5 - 2cm';
        $drawOnPage5()->assertJsonPath('updated_count', 1);

        $this->assertSame('b1_split_p5.png', $capturedFilename);
        $this->assertSame('Ck 1,5 - 2cm', $field->fresh()->value);
        $this->assertSame(5, $field->fresh()->page_no);
        $this->assertEquals([0.21, 0.13, 0.4, 0.03], $pages[5]->fresh()->meta['field_bboxes']['c09.tra_loi'] ?? null);
        $this->assertArrayNotHasKey('c09.tra_loi', $pages[4]->fresh()->meta['field_bboxes']);

        // Ô khác trên trang 4 không bị ảnh hưởng
        $this->assertSame(4, $sibling->fresh()->page_no);
        $this->assertEquals([0.2, 0.8, 0.4, 0.03], $pages[4]->fresh()->meta['field_bboxes']['c10.tra_loi'] ?? null);

        $event = LabelOcrFieldEvent::where('field_id', $field->id)->where('action', 'ocr')->latest('id')->firstOrFail();
        $this->assertSame(4, $event->meta['from_page_no'] ?? null);
        $this->assertSame(5, $event->meta['page_no'] ?? null);

        // Giao diện đọc /data: trường nằm ở trang 5 kèm đúng khung của trang 5
        $data = collect($this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->json('fields'))->firstWhere('id', $field->id);
        $this->assertSame(5, $data['page_no']);
        $this->assertEquals([0.21, 0.13, 0.4, 0.03], $data['bbox_norm']);
    }

    public function test_real_scan_uses_scan_detected_bbox_norm_and_never_falls_back_to_template_layout_bbox(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3010');
        $this->actingAs($admin)->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])->assertOk();

        $llama = LabelOcrModel::where('name', 'LlamaParse (Online)')->firstOrFail();
        $llama->update(['secret' => 'llx-RealScanBboxTest9999', 'enabled' => true]);

        // Tạo phiếu từ PDF scan thật (chưa có field_bboxes)
        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0510',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        Storage::disk('ocr')->put('originals/b1_scan_p2.png', $this->samplePngBytes());
        Storage::disk('ocr')->put('aligned/b1_scan_p2.png', $this->samplePngBytes());

        $page = LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 2,
            'original_path' => 'uploads/real_scan.pdf',
            'aligned_path' => 'aligned/b1_scan_p2.png',
            'status' => 'ready',
            'meta' => [
                'original_png_path' => 'originals/b1_scan_p2.png',
            ],
        ]);

        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Chùm hoa chấm đen',
            'ocr_text' => 'Chùm hoa chấm đen',
            'status' => 'pending',
        ]);

        // 1. Khi trang là bản scan thật nhưng chưa có field_bboxes -> KHÔNG rò rỉ bbox bố cục tĩnh của LibreOffice
        $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.bbox', null)
            ->assertJsonPath('fields.0.bbox_norm', null)
            ->assertJsonPath('fields.0.bbox_source', 'none');

        // 2. Chạy OCR lại trang -> /v1/ocr trả về bbox_norm thật phát hiện trên tờ scan -> lưu vào meta['field_bboxes']
        Http::fake([
            '*/v1/ocr' => Http::response([
                'results' => [[
                    'field_key' => 'c09.tra_loi',
                    'text' => 'chùm hoa có vết chấm đen',
                    'conf' => null,
                    'bbox_norm' => [0.11, 0.41, 0.79, 0.085],
                    'words' => [],
                    'latency_ms' => 210,
                ]],
                'usage' => ['calls' => 1, 'images' => 1],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/reocr", [
                'model_id' => $llama->id,
                'scope' => 'page',
                'page_no' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 1);

        $this->assertEquals([0.11, 0.41, 0.79, 0.085], $page->fresh()->meta['field_bboxes']['c09.tra_loi'] ?? null);
        $this->assertSame('scan', $page->fresh()->meta['bbox_source'] ?? null);

        // /data phải trả về đúng bbox_norm thật và giữ bbox=null
        $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.bbox', null)
            ->assertJsonPath('fields.0.bbox_source', 'scan')
            ->assertJsonPath('fields.0.bbox_norm.0', 0.11)
            ->assertJsonPath('fields.0.bbox_norm.1', 0.41)
            ->assertJsonPath('fields.0.bbox_norm.2', 0.79)
            ->assertJsonPath('fields.0.bbox_norm.3', 0.085);

        // 3. ProcessOcrPage cũng phải lưu field_bboxes + is_real_scan từ /v1/process vào page->meta
        $form2 = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'status' => 'pending',
            'created_by' => $admin->id,
        ]);
        Storage::disk('ocr')->put('uploads/scan2.png', $this->samplePngBytes());
        $page2 = LabelOcrPage::create([
            'form_id' => $form2->id,
            'page_no' => 2,
            'original_path' => 'uploads/scan2.png',
            'status' => 'pending',
        ]);
        $job2 = LabelOcrJob::create([
            'model_id' => $llama->id,
            'scope' => 'page',
            'target_ids' => [$page2->id],
            'status' => 'queued',
            'progress' => 0,
            'created_by' => $admin->id,
        ]);

        Http::fake([
            '*/v1/process' => Http::response([
                'pages' => [[
                    'template_id' => 'b1',
                    'template_version' => '1.0',
                    'page_no' => 2,
                    'is_real_scan' => true,
                    'image_size' => [1428, 2084],
                    'field_bboxes' => [
                        'c09.tra_loi' => [0.14, 0.48, 0.74, 0.07],
                    ],
                    'original_png_b64' => base64_encode($this->samplePngBytes()),
                    'aligned_png_b64' => base64_encode($this->samplePngBytes()),
                    'fields' => [[
                        'field_key' => 'c09.tra_loi',
                        'page_no' => 2,
                        'ocr_text' => 'quả bị đốm nâu',
                        'bbox_norm' => [0.14, 0.48, 0.74, 0.07],
                        'words' => [],
                    ]],
                ]],
                'usage' => ['calls' => 1, 'images' => 1],
            ], 200),
        ]);

        ProcessOcrPage::dispatchSync($job2->id, $form2->id, $page2->id, 'b1', $llama->id);

        $freshPage2 = $page2->fresh();
        $this->assertTrue((bool) ($freshPage2->meta['is_real_scan'] ?? false));
        $this->assertSame('scan', $freshPage2->meta['bbox_source'] ?? null);
        $this->assertEquals([1428, 2084], $freshPage2->meta['image_size'] ?? null);
        $this->assertEquals([0.14, 0.48, 0.74, 0.07], $freshPage2->meta['field_bboxes']['c09.tra_loi'] ?? null);
    }

    public function test_security_ssrf_endpoint_validation_and_secret_host_binding(): void
    {
        $admin = $this->createUserWithRole('admin', 'Quản trị', '2099');

        Http::fake(['*/v1/health' => Http::response(['ok' => true], 200)]);

        foreach ([
            'http://169.254.169.254/latest/meta-data/',
            'http://[::ffff:169.254.169.254]/v1',
            'file:///etc/passwd',
            'http://metadata.google.internal/computeMetadata/v1/',
            'http://user:pass@example.com/v1',
        ] as $badEndpoint) {
            $this->actingAs($admin)
                ->postJson('/labeler/ocr/models', [
                    'name' => 'Bad SSRF Model',
                    'kind' => 'online',
                    'provider' => 'openai_compatible',
                    'endpoint' => $badEndpoint,
                    'model_name' => 'gemini-3.8-flash',
                    'secret' => 'sk-test',
                ])
                ->assertStatus(422);

            $this->actingAs($admin)
                ->postJson('/labeler/ocr/models/verify', [
                    'kind' => 'online',
                    'provider' => 'openai_compatible',
                    'endpoint' => $badEndpoint,
                    'model_name' => 'gemini-3.8-flash',
                    'secret' => 'sk-test',
                ])
                ->assertStatus(422);
        }

        $createRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/models', [
                'name' => 'Gemini Legit',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model_name' => 'gemini-3.8-flash',
                'secret' => 'secret-google-key',
                'enabled' => true,
            ])
            ->assertCreated();
        $modelId = (int) $createRes->json('model.id');

        // Đổi endpoint host khi update/verify mà không nhập lại key -> bị chặn
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$modelId}", [
                'name' => 'Gemini Legit',
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'endpoint' => 'https://evil.example.com/v1',
                'model_name' => 'gemini-3.8-flash',
                'enabled' => true,
            ])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/verify', [
                'model_id' => $modelId,
                'kind' => 'online',
                'provider' => 'openai_compatible',
                'endpoint' => 'https://evil.example.com/v1',
                'model_name' => 'gemini-3.8-flash',
            ])
            ->assertStatus(422);

        // Env LLAMA_CLOUD_API_KEY không được gửi tới endpoint tuỳ chỉnh
        config(['services.ocr.llama_cloud_api_key' => 'llx-shared-env-secret']);
        $customLlama = LabelOcrModel::create([
            'name' => 'Llama Custom Host',
            'kind' => 'online',
            'provider' => 'llamaparse',
            'config' => ['endpoint' => 'https://custom.example.com'],
            'secret' => null,
            'enabled' => true,
        ]);

        $modelService = app(\App\Services\Ocr\OcrModelService::class);
        $this->assertFalse($modelService->hasApiKey($customLlama));
        $this->assertNull($modelService->buildServiceConfig($customLlama)['secret']);
    }

    public function test_models_index_renders_streamlined_ui_and_conditional_kind_filter(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.llama_cloud_api_key' => '']);
        $this->seed(OcrModelSeeder::class);
        $admin = $this->createUserWithRole('admin', 'Quản trị UI', '9101');
        Http::fake(['*/v1/health' => Http::response(['status' => 'ok'], 200)]);

        // Với 3 mô hình mặc định: giao diện tinh gọn không hiện ma trận 21 dropdown, nút trùng lặp hay thanh lọc thừa
        $this->actingAs($admin)
            ->get('/labeler/ocr/models')
            ->assertOk()
            ->assertSee('Không cần')
            ->assertSee('Chưa có key')
            ->assertSee('Cấu hình tại Mẫu phiếu')
            ->assertSee(route('labeler.ocr.templates.index'))
            ->assertDontSee('ocr-btn-quick-gemini')
            ->assertDontSee('ocr-btn-quick-llama')
            ->assertDontSee('ocr-btn-compare-models')
            ->assertDontSee('Cho phép Online')
            ->assertDontSee('ocr-online-toggle-btn')
            ->assertDontSee('Mô Hình Mặc Định Theo Mẫu Phiếu')
            ->assertDontSee('ocr-chip-row');

        // Khi đang lọc theo ?kind=local thì hiện thanh lọc để dễ quay về Tất cả
        $this->actingAs($admin)
            ->get('/labeler/ocr/models?kind=local')
            ->assertOk()
            ->assertSee('ocr-chip-row')
            ->assertSee('PaddleOCR-VL');
    }

    public function test_admin_can_disable_or_delete_last_local_model_and_default_falls_back_to_online(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.llama_cloud_api_key' => '']);
        $this->seed(OcrModelSeeder::class);
        $admin = $this->createUserWithRole('admin', 'Quản trị Online Only', '9102');

        $local = LabelOcrModel::where('kind', 'local')->firstOrFail();
        $llama = LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $llama->update(['secret' => 'llx-demo-key-9999', 'enabled' => true]);

        $this->actingAs($admin)
            ->postJson('/labeler/ocr/models/toggle-online', ['allow' => true])
            ->assertOk();

        // Admin có thể tắt mô hình Local cuối cùng mà không bị chặn bởi ràng buộc PII
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$local->id}", ['toggle_enabled' => 1])
            ->assertOk()
            ->assertJsonPath('model.enabled', false);

        // Khi không còn Local đang bật, resolveDefaultModel tự chọn mô hình Online khả dụng có API key
        $resolved = app(\App\Services\Ocr\OcrModelService::class)->resolveDefaultModel('b1');
        $this->assertNotNull($resolved);
        $this->assertSame($llama->id, $resolved->id);

        // Admin cũng có thể xóa mô hình Local cuối cùng nếu chỉ dùng Online
        $this->actingAs($admin)
            ->deleteJson("/labeler/ocr/models/{$local->id}")
            ->assertOk();
        $this->assertDatabaseMissing('label_ocr_models', ['id' => $local->id]);
    }

    public function test_enabling_local_or_online_model_verifies_connectivity_and_reports_error_when_unreachable(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.llama_cloud_api_key' => '']);
        $this->seed(OcrModelSeeder::class);
        $admin = $this->createUserWithRole('admin', 'Quản trị Check Local', '9103');

        $local = LabelOcrModel::where('kind', 'local')->firstOrFail();
        $gemini = LabelOcrModel::where('provider', 'openai_compatible')->firstOrFail();

        // Khi Local đang bật sẵn trong DB, trang /models hiển thị trạng thái chờ kiểm tra (data-auto-verify="1")
        $failVerify = [
            'ok' => false,
            'latency_ms' => 2,
            'message' => 'Không kết nối được tới http://127.0.0.1:8000/v1: Connection refused',
        ];
        Http::fake([
            '*/v1/health' => Http::response(['status' => 'ok'], 200),
            '*/v1/models/verify' => Http::sequence()
                ->push($failVerify, 200)
                ->push($failVerify, 200)
                ->push($failVerify, 200)
                ->push([
                    'ok' => true,
                    'latency_ms' => 14,
                    'message' => "Kết nối thành công tới model 'PaddleOCR-VL'.",
                ], 200),
        ]);

        $this->actingAs($admin)
            ->get('/labeler/ocr/models')
            ->assertOk()
            ->assertSee('data-auto-verify="1"', false)
            ->assertSee('Đang kiểm tra...');

        // Tắt Local trước để test luồng bật lại
        $local->update(['enabled' => false]);

        // 1. Khi endpoint Local không kết nối được -> chặn bật và báo lỗi rõ
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$local->id}", ['toggle_enabled' => 1])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertFalse($local->fresh()->enabled);

        $this->actingAs($admin)
            ->put("/labeler/ocr/models/{$local->id}", ['toggle_enabled' => 1])
            ->assertRedirect(route('labeler.ocr.models.index'))
            ->assertSessionHas('error');
        $this->assertFalse($local->fresh()->enabled);

        // 2. Lưu form Sửa Local với enabled=1 khi server chết -> vẫn lưu cấu hình nhưng giữ tắt và báo lỗi
        $this->actingAs($admin)
            ->put("/labeler/ocr/models/{$local->id}", [
                'name' => 'PaddleOCR-VL Local',
                'kind' => 'local',
                'provider' => 'local_openai',
                'endpoint' => 'http://127.0.0.1:8000/v1',
                'model_name' => 'PaddleOCR-VL',
                'enabled' => 1,
            ])
            ->assertRedirect(route('labeler.ocr.models.index'))
            ->assertSessionHas('error');
        $this->assertSame('PaddleOCR-VL Local', $local->fresh()->name);
        $this->assertFalse($local->fresh()->enabled);

        // 3. Bật mô hình Online chưa có API key -> chặn bật và báo lỗi thiếu key
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$gemini->id}", ['toggle_enabled' => 1])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertFalse($gemini->fresh()->enabled);

        // 4. Khi endpoint Local kết nối thành công -> cho phép bật
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/models/{$local->id}", ['toggle_enabled' => 1])
            ->assertOk()
            ->assertJsonPath('model.enabled', true);
        $this->assertTrue($local->fresh()->enabled);
    }

    public function test_warns_and_blocks_upload_when_no_ocr_model_is_enabled_or_exists(): void
    {
        Storage::fake('ocr');
        Queue::fake();
        config(['services.ocr.llama_cloud_api_key' => '']);
        $admin = $this->createUserWithRole('admin', 'Quản trị Trống Model', '9104');
        $manager = $this->createUserWithRole('manager', 'Cán bộ Trống Model', '9105');

        Http::fake(['*/v1/health' => Http::response(['status' => 'ok'], 200)]);

        // 1. Khi chưa có bất kỳ mô hình nào trong DB
        $this->actingAs($admin)
            ->get('/labeler/ocr/models')
            ->assertOk()
            ->assertSee('ocr-no-active-model-alert')
            ->assertSee('Chưa có mô hình OCR nào trong hệ thống');

        $this->actingAs($admin)
            ->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('ocr-upload-no-model-alert')
            ->assertSee('Bật mô hình OCR')
            ->assertDontSee('id="ocr-dropzone"', false);

        $this->actingAs($manager)
            ->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('ocr-upload-no-model-alert')
            ->assertSee('liên hệ quản trị viên');

        // Tải phiếu lên khi không có mô hình nào bật -> bị chặn 422 và không tạo phiếu rác
        $img = UploadedFile::fake()->image('no_model.png', 100, 140);
        $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$img],
                'template_hint' => 'freeform',
            ])
            ->assertStatus(422);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('label_ocr_forms', 0);

        // 2. Khi có mô hình nhưng tất cả đều đang tắt -> vẫn hiện cảnh báo trên trang /models và Workspace
        $this->seed(OcrModelSeeder::class);
        LabelOcrModel::query()->update(['enabled' => false]);

        $this->actingAs($admin)
            ->get('/labeler/ocr/models')
            ->assertOk()
            ->assertSee('ocr-no-active-model-alert')
            ->assertSee('Hiện chưa có mô hình OCR nào đang bật');

        $form = LabelOcrForm::create([
            'template_id' => 'freeform',
            'template_version' => '1.0',
            'code' => 'FF-001',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get("/labeler/ocr/forms/{$form->id}")
            ->assertOk()
            ->assertSee('Chưa bật mô hình OCR');

        $retryUrl = "/labeler/ocr/forms/{$form->id}/retry";
        $this->postJson($retryUrl)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => \App\Services\Ocr\OcrModelService::NO_ENABLED_MODEL_MESSAGE]);
        $this->from('/labeler/ocr')->post($retryUrl)
            ->assertRedirect('/labeler/ocr')
            ->assertSessionHas('warning');
        $this->assertSame('ready', $form->fresh()->status);
        Queue::assertNothingPushed();
    }
}
