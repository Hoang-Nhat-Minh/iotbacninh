<?php

namespace Tests\Feature\Ocr;

use App\Jobs\Ocr\ProcessOcrPage;
use App\Models\Account\Role;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrMark;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrPiiViewer;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use Database\Seeders\OcrModelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OcrPhase1IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $slug, string $name, string $phoneSuffix): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $name]);

        return User::create([
            'role_id' => $role->id,
            'username' => "{$slug}_{$phoneSuffix}",
            'name' => $name,
            'phone' => "091000{$phoneSuffix}",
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
            'title' => 'Phiếu thu thập tri thức – Người trồng vải',
            'audience' => 'Người trồng vải',
            'pages' => 7,
            'schema' => [
                'fields' => [
                    [
                        'id' => 'c01.ho_ten',
                        'page' => 1,
                        'question' => 'Câu 1',
                        'label' => 'Họ và tên người trả lời',
                        'type' => 'text_line',
                        'pii' => true,
                        'bbox' => [120, 420, 460, 48],
                    ],
                    [
                        'id' => 'c09.tra_loi',
                        'page' => 2,
                        'question' => 'Câu 9',
                        'label' => 'Dấu hiệu đầu tiên của bệnh sương mai',
                        'type' => 'text_block',
                        'verbatim' => true,
                        'pii' => false,
                        'bbox' => [110, 320, 980, 140],
                    ],
                ],
            ],
        ]);
    }

    public function test_upload_dispatches_to_ocr_queue(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2001');

        Queue::fake();
        $file = UploadedFile::fake()->image('phieu_b1.png', 100, 140);

        $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$file],
                'template_hint' => 'b1',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        Queue::assertPushedOn('ocr', ProcessOcrPage::class);
    }

    public function test_upload_processes_multipage_pdf_via_ocr_service(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2001b');

        $alignedB64 = base64_encode($this->samplePngBytes());
        Http::fake([
            '*/v1/process' => Http::response([
                'pages' => [
                    [
                        'template_id' => 'b1',
                        'template_version' => '1.0',
                        'page_no' => 1,
                        'confidence' => 0.96,
                        'needs_assignment' => false,
                        'align_score' => 0.94,
                        'aligned_png_b64' => $alignedB64,
                        'form_code_guess' => 'B1-0127',
                        'fields' => [
                            [
                                'field_key' => 'c01.ho_ten',
                                'ocr_text' => 'Nguyễn Văn Thịnh',
                                'ocr_conf' => 0.95,
                                'words' => [['text' => 'Nguyễn', 'bbox' => [120, 420, 90, 36], 'conf' => 0.95]],
                            ],
                        ],
                    ],
                    [
                        'template_id' => 'b1',
                        'template_version' => '1.0',
                        'page_no' => 2,
                        'confidence' => 0.93,
                        'needs_assignment' => false,
                        'align_score' => 0.92,
                        'aligned_png_b64' => $alignedB64,
                        'fields' => [
                            [
                                'field_key' => 'c09.tra_loi',
                                'ocr_text' => 'Chùm hoa bị thăm đen, lớp mốc trăng như bui',
                                'ocr_conf' => 0.71,
                                'words' => [
                                    ['text' => 'Chùm', 'bbox' => [120, 330, 80, 30], 'conf' => 0.95],
                                    ['text' => 'thăm', 'bbox' => [280, 330, 80, 30], 'conf' => 0.62],
                                    ['text' => 'trăng', 'bbox' => [540, 330, 80, 30], 'conf' => 0.58],
                                    ['text' => 'bui', 'bbox' => [700, 330, 60, 30], 'conf' => 0.55],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $pdf = UploadedFile::fake()->create('B1-0127.pdf', 120, 'application/pdf');
        $res = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$pdf],
                'template_hint' => 'b1',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $formId = $res->json('forms.0.id');
        $form = LabelOcrForm::findOrFail($formId);

        $this->assertSame('B1-0127', $form->code);
        $this->assertSame('ready', $form->status);
        $this->assertDatabaseCount('label_ocr_pages', 2);
        $this->assertDatabaseHas('label_ocr_fields', [
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
        ]);
        $this->assertDatabaseHas('label_ocr_field_events', [
            'action' => 'ocr',
        ]);

        // Kiểm tra tệp lưu trên disk private ocr, không nằm trong public/
        $page2 = LabelOcrPage::where('form_id', $form->id)->where('page_no', 2)->firstOrFail();
        Storage::disk('ocr')->assertExists($page2->original_path);
        Storage::disk('ocr')->assertExists($page2->aligned_path);
    }

    public function test_offline_ocr_service_marks_form_error_and_retry_recovers(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2002');

        $attempts = 0;
        Http::fake([
            '*/v1/process' => function () use (&$attempts) {
                $attempts++;
                if ($attempts === 1) {
                    throw new ConnectionException('Connection refused');
                }

                return Http::response([
                    'pages' => [[
                        'template_id' => 'b1',
                        'page_no' => 1,
                        'align_score' => 0.9,
                        'aligned_png_b64' => base64_encode($this->samplePngBytes()),
                        'fields' => [],
                    ]],
                ], 200);
            },
        ]);

        $file = UploadedFile::fake()->image('scan_fail.png', 100, 140);
        $res = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', ['files' => [$file], 'template_hint' => 'b1'])
            ->assertCreated();

        $formId = $res->json('forms.0.id');
        $this->assertDatabaseHas('label_ocr_forms', ['id' => $formId, 'status' => 'error']);

        // Các phần khác của labeler vẫn hoạt động bình thường
        $this->actingAs($manager)->get('/labeler/dashboard')->assertOk();

        // Bật lại ocr_service và bấm Thử lại (lần gọi HTTP thứ 2 trả 200)
        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$formId}/retry")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(2, $attempts);
        $this->assertDatabaseHas('label_ocr_forms', ['id' => $formId, 'status' => 'ready']);
    }

    public function test_pii_image_and_field_masking_enforced_for_non_pii_managers(): void
    {
        Storage::fake('ocr');
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '2003');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2004');

        // Form B1 có 1 trường PII (c01.ho_ten) và 1 trường thường (c09.tra_loi)
        $b1Form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0200',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        $imgPath = 'aligned/b1_200_p1.png';
        Storage::disk('ocr')->put($imgPath, $this->samplePngBytes());
        LabelOcrPage::create([
            'form_id' => $b1Form->id,
            'page_no' => 1,
            'original_path' => $imgPath,
            'aligned_path' => $imgPath,
            'status' => 'ready',
        ]);

        LabelOcrField::create([
            'form_id' => $b1Form->id,
            'field_key' => 'c01.ho_ten',
            'page_no' => 1,
            'value' => 'Nguyễn Văn Bí Mật',
            'ocr_text' => 'Nguyễn Văn Bí Mật',
            'status' => 'pending',
        ]);

        LabelOcrField::create([
            'form_id' => $b1Form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Mốc trắng đầu cành',
            'ocr_text' => 'Mốc trắng đầu cành',
            'status' => 'pending',
        ]);

        // Manager chưa có quyền PII thấy trường PII bị che và ảnh vẫn trả 200
        $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$b1Form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.pii', true)
            ->assertJsonPath('fields.0.pii_masked', true)
            ->assertJsonPath('fields.0.value', '[Đã ẩn dữ liệu cá nhân]')
            ->assertJsonPath('fields.0.ocr_text', null)
            ->assertJsonPath('fields.1.pii_masked', false)
            ->assertJsonPath('fields.1.value', 'Mốc trắng đầu cành');

        $imgRes = $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$b1Form->id}/pages/1/image")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->assertNotSame($this->samplePngBytes(), $imgRes->getContent());

        // Fail-closed: nếu ảnh trên trang có PII bị hỏng không thể che vùng -> chặn trả ảnh (503)
        Storage::disk('ocr')->put('aligned/b1_corrupt_p1.png', 'not-a-valid-png');
        $corruptForm = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-CORRUPT',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        LabelOcrPage::create([
            'form_id' => $corruptForm->id,
            'page_no' => 1,
            'original_path' => 'aligned/b1_corrupt_p1.png',
            'aligned_path' => 'aligned/b1_corrupt_p1.png',
            'status' => 'ready',
        ]);
        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$corruptForm->id}/pages/1/image")
            ->assertStatus(503);

        // Form danh sách DS5 chặn hoàn toàn với manager chưa có quyền PII
        $ds5Form = LabelOcrForm::create([
            'template_id' => 'ds5_b3',
            'template_version' => '1.0',
            'code' => 'DS5-01',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        Storage::disk('ocr')->put('aligned/ds5_p1.png', $this->samplePngBytes());
        LabelOcrPage::create([
            'form_id' => $ds5Form->id,
            'page_no' => 1,
            'original_path' => 'aligned/ds5_p1.png',
            'aligned_path' => 'aligned/ds5_p1.png',
            'status' => 'ready',
        ]);

        $this->actingAs($manager)->getJson("/labeler/ocr/forms/{$ds5Form->id}")->assertForbidden();
        $this->actingAs($manager)->get("/labeler/ocr/forms/{$ds5Form->id}/pages/1/image")->assertForbidden();

        // Sau khi cấp quyền PII cho manager -> mở được DS5 và xem được tên
        LabelOcrPiiViewer::create(['user_id' => $manager->id, 'granted_by' => $admin->id]);

        $this->actingAs($manager)->get("/labeler/ocr/forms/{$ds5Form->id}")->assertOk();
        $this->actingAs($manager)->get("/labeler/ocr/forms/{$ds5Form->id}/pages/1/image")->assertOk();
        $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$b1Form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.pii_masked', false)
            ->assertJsonPath('fields.0.value', 'Nguyễn Văn Bí Mật');
    }

    public function test_save_field_normalizes_nfc_records_events_approves_marks_and_assigns(): void
    {
        $this->seedB1Template();
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2005');

        $form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-0300',
            'status' => 'ready',
            'created_by' => $manager->id,
        ]);

        $page = LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 2,
            'original_path' => 'uploads/p2.png',
            'status' => 'ready',
            'needs_assignment' => true,
        ]);

        $field = LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 2,
            'value' => 'Mốc trăng như bui',
            'ocr_text' => 'Mốc trăng như bui',
            'ocr_conf' => 0.72,
            'status' => 'pending',
        ]);

        // Gán lại trang xoá cờ needs_assignment
        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$form->id}/pages/2/assign", [
                'template_id' => 'b1',
                'target_page_no' => 2,
                'page_id' => $page->id,
            ])
            ->assertOk()
            ->assertJsonPath('page.needs_assignment', false);

        // Lưu sửa chữ (NFD -> NFC)
        $nfdText = "Mo\u{0302}\u{0301}c tra\u{0306}\u{0301}ng nhu\u{031b} bu\u{0323}i";
        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$form->id}/fields/{$field->id}", [
                'value' => $nfdText,
                'status' => 'edited',
            ])
            ->assertOk();

        if (class_exists(\Normalizer::class)) {
            $this->assertSame('Mốc trắng như bụi', $field->fresh()->value);
        }

        $this->assertDatabaseHas('label_ocr_field_events', [
            'field_id' => $field->id,
            'user_id' => $manager->id,
            'action' => 'edit',
        ]);

        // Tạo dấu đỏ + bình luận -> trạng thái phiếu chuyển thành needs_review
        $markRes = $this->actingAs($manager)
            ->postJson('/labeler/ocr/marks', [
                'form_id' => $form->id,
                'field_id' => $field->id,
                'color' => 'red',
                'comment' => 'Kiểm tra lại câu này',
            ])
            ->assertCreated()
            ->assertJsonPath('form_status', 'needs_review');

        $markId = $markRes->json('mark.id');
        $this->assertDatabaseHas('label_ocr_comments', [
            'mark_id' => $markId,
            'body' => 'Kiểm tra lại câu này',
        ]);

        // Giải quyết dấu đỏ & duyệt cả trang: manager bị chặn 403, chỉ admin mới đóng dấu đỏ & duyệt được
        $this->actingAs($manager)
            ->patchJson("/labeler/ocr/marks/{$markId}/resolve")
            ->assertForbidden();

        $this->actingAs($manager)
            ->deleteJson("/labeler/ocr/marks/{$markId}")
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$form->id}/pages/2/approve")
            ->assertForbidden();

        $admin = $this->createUserWithRole('admin', 'Chuyên gia duyệt', '2099');
        $this->actingAs($admin)
            ->patchJson("/labeler/ocr/marks/{$markId}/resolve")
            ->assertOk();

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$form->id}/pages/2/approve")
            ->assertOk()
            ->assertJsonPath('form_status', 'approved');

        $this->assertSame('approved', $field->fresh()->status);
    }

    public function test_table_cells_and_matrix_rows_resolve_from_template_schema(): void
    {
        $this->seed(OcrModelSeeder::class);
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2006');

        LabelOcrTemplate::create([
            'template_id' => 'b2',
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => 'Phiếu B2 test bảng và ma trận',
            'audience' => 'Cán bộ',
            'pages' => 8,
            'schema' => [
                'template_id' => 'b2',
                'version' => '1.0',
                'kind' => 'questionnaire',
                'pages' => 8,
                'fields' => [
                    [
                        'id' => 'c20',
                        'page' => 4,
                        'section' => 'II',
                        'question' => 'Câu 20',
                        'prompt' => 'Hoạt chất đang khuyến cáo cho hai đối tượng:',
                        'label' => 'Hoạt chất đang khuyến cáo cho hai đối tượng:',
                        'type' => 'table',
                        'pii' => false,
                        'bbox' => [120, 200, 1200, 240],
                        'columns' => [
                            ['value' => 'hoat_chat', 'label' => 'Hoạt chất'],
                            ['value' => 'lieu_luong', 'label' => 'Liều lượng'],
                            ['value' => 'thoi_gian_cach_ly', 'label' => 'Thời gian cách ly'],
                        ],
                        'rows' => [
                            [
                                'value' => 'sau_duc_cuong_qua',
                                'label' => 'Sâu đục cuống quả',
                                'page' => 4,
                                'cells' => [
                                    [420, 260, 300, 70],
                                    [720, 260, 250, 70],
                                    [970, 260, 250, 70],
                                ],
                            ],
                            [
                                'value' => 'benh_suong_mai',
                                'label' => 'Bệnh sương mai',
                                'page' => 4,
                                'cells' => [
                                    [420, 330, 300, 70],
                                    [720, 330, 250, 70],
                                    [970, 330, 250, 70],
                                ],
                            ],
                        ],
                    ],
                    [
                        'id' => 'c20.ghi_chu',
                        'page' => 4,
                        'section' => 'II',
                        'question' => 'Câu 20',
                        'prompt' => 'Hoạt chất đang khuyến cáo cho hai đối tượng:',
                        'label' => 'Ghi chú riêng Câu 20',
                        'type' => 'text_line',
                        'pii' => false,
                        'bbox' => [120, 460, 800, 44],
                    ],
                    [
                        'id' => 'c28',
                        'page' => 4,
                        'section' => 'II',
                        'question' => 'Câu 28',
                        'prompt' => 'Nội dung nào Chatbot tự trả lời?',
                        'label' => 'Nội dung nào Chatbot tự trả lời?',
                        'type' => 'checkbox_matrix',
                        'pii' => false,
                        'bbox' => [120, 540, 1200, 200],
                        'columns' => [
                            ['value' => 'tu_tra_loi', 'label' => 'Chatbot tự trả lời'],
                            ['value' => 'can_xac_nhan', 'label' => 'Cần cán bộ xác nhận'],
                        ],
                        'rows' => [
                            [
                                'value' => 'nhan_dang_anh',
                                'label' => 'Nhận dạng sâu bệnh qua ảnh',
                                'page' => 4,
                                'cells' => [[600, 600, 300, 50], [900, 600, 300, 50]],
                            ],
                            [
                                'value' => 'chon_thuoc',
                                'label' => 'Chọn thuốc',
                                'page' => 4,
                                'cells' => [[600, 650, 300, 50], [900, 650, 300, 50]],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $form = LabelOcrForm::create([
            'template_id' => 'b2',
            'template_version' => '1.0',
            'code' => 'B2-999',
            'status' => 'ready',
            'created_by' => $manager->id,
        ]);

        LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 4,
            'original_path' => 'uploads/b2_p4.png',
            'status' => 'ready',
        ]);

        LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c20.sau_duc_cuong_qua.hoat_chat',
            'page_no' => 4,
            'value' => 'Abamectin',
            'ocr_text' => 'Abamectin',
            'status' => 'pending',
        ]);
        LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c28.chon_thuoc',
            'page_no' => 4,
            'value' => 'can_xac_nhan',
            'ocr_text' => 'can_xac_nhan',
            'status' => 'pending',
        ]);
        LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'c20.ghi_chu',
            'page_no' => 4,
            'value' => 'Không pha trộn',
            'ocr_text' => 'Không pha trộn',
            'status' => 'pending',
        ]);

        $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$form->id}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.field_key', 'c20.sau_duc_cuong_qua.hoat_chat')
            ->assertJsonPath('fields.0.type', 'text_line')
            ->assertJsonPath('fields.0.table_id', 'c20')
            ->assertJsonPath('fields.0.bbox', [420, 260, 300, 70])
            ->assertJsonPath('fields.1.field_key', 'c28.chon_thuoc')
            ->assertJsonPath('fields.1.type', 'checkbox_group')
            ->assertJsonPath('fields.1.options.0.value', 'tu_tra_loi')
            ->assertJsonPath('fields.1.options.1.value', 'can_xac_nhan')
            ->assertJsonPath('fields.1.bbox', [600, 650, 600, 50])
            ->assertJsonPath('fields.2.field_key', 'c20.ghi_chu')
            ->assertJsonPath('fields.2.type', 'text_line')
            ->assertJsonPath('fields.2.bbox', [120, 460, 800, 44]);
    }

    public function test_user_can_delete_and_bulk_delete_forms_with_pii_enforcement(): void
    {
        Storage::fake('ocr');
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '2007');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2008');

        $b1a = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-DEL-1',
            'status' => 'ready',
            'created_by' => $manager->id,
        ]);
        Storage::disk('ocr')->put('uploads/del1.png', $this->samplePngBytes());
        Storage::disk('ocr')->put('aligned/del1.png', $this->samplePngBytes());
        LabelOcrPage::create([
            'form_id' => $b1a->id,
            'page_no' => 1,
            'original_path' => 'uploads/del1.png',
            'aligned_path' => 'aligned/del1.png',
            'status' => 'ready',
        ]);
        LabelOcrField::create([
            'form_id' => $b1a->id,
            'field_key' => 'c09.tra_loi',
            'page_no' => 1,
            'value' => 'Test xóa',
            'status' => 'pending',
        ]);

        $b1b = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-DEL-2',
            'status' => 'error',
            'created_by' => $manager->id,
        ]);
        $ds5 = LabelOcrForm::create([
            'template_id' => 'ds5_b3',
            'template_version' => '1.0',
            'code' => 'DS5-DEL-1',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        // Manager không có quyền PII không xóa được DS5
        $this->actingAs($manager)
            ->deleteJson("/labeler/ocr/forms/{$ds5->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('label_ocr_forms', ['id' => $ds5->id]);

        // Xóa đơn lẻ phiếu B1 -> xóa sạch DB và tệp trên disk ocr
        $this->actingAs($manager)
            ->deleteJson("/labeler/ocr/forms/{$b1a->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('label_ocr_forms', ['id' => $b1a->id]);
        $this->assertDatabaseMissing('label_ocr_pages', ['form_id' => $b1a->id]);
        $this->assertDatabaseMissing('label_ocr_fields', ['form_id' => $b1a->id]);
        Storage::disk('ocr')->assertMissing('uploads/del1.png');
        Storage::disk('ocr')->assertMissing('aligned/del1.png');

        // Xóa hàng loạt: chỉ xóa B1-DEL-2, bỏ qua DS5 không có quyền
        $this->actingAs($manager)
            ->postJson('/labeler/ocr/forms/bulk-delete', [
                'form_ids' => [$b1b->id, $ds5->id],
            ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 1);

        $this->assertDatabaseMissing('label_ocr_forms', ['id' => $b1b->id]);
        $this->assertDatabaseHas('label_ocr_forms', ['id' => $ds5->id]);

        // Admin xóa được DS5
        $this->actingAs($admin)
            ->deleteJson("/labeler/ocr/forms/{$ds5->id}")
            ->assertOk();
        $this->assertDatabaseMissing('label_ocr_forms', ['id' => $ds5->id]);
    }

    public function test_original_variant_serves_png_for_pdf_uploads_and_renders_on_the_fly_when_missing(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2009');
        $origPngBytes = $this->samplePngBytes();
        $alignedPngBytes = $this->samplePngBytes();

        Http::fake([
            '*/v1/process' => Http::response([
                'pages' => [
                    [
                        'template_id' => 'b1',
                        'template_version' => '1.0',
                        'page_no' => 1,
                        'confidence' => 0.96,
                        'needs_assignment' => false,
                        'align_score' => 0.92,
                        'original_png_b64' => base64_encode($origPngBytes),
                        'aligned_png_b64' => base64_encode($alignedPngBytes),
                        'form_code_guess' => 'B1-ORIG-01',
                        'fields' => [],
                    ],
                ],
            ], 200),
            '*/v1/pdf/page' => Http::response($origPngBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        // Case A: Upload PDF có trả original_png_b64 -> lưu originals/ và trả Content-Type image/png khi xem ?variant=original
        $pdf = UploadedFile::fake()->create('scan_orig.pdf', 100, 'application/pdf');
        $res = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$pdf],
                'template_hint' => 'b1',
            ])
            ->assertCreated();

        $formId = (int) $res->json('forms.0.id');
        $page = LabelOcrPage::where('form_id', $formId)->firstOrFail();
        $origPngPath = $page->meta['original_png_path'] ?? null;
        $this->assertNotEmpty($origPngPath);
        Storage::disk('ocr')->assertExists($origPngPath);

        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/1/image?variant=original")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Xóa phiếu phải xóa cả file ảnh originals/
        $this->actingAs($manager)
            ->deleteJson("/labeler/ocr/forms/{$formId}")
            ->assertOk();
        Storage::disk('ocr')->assertMissing($origPngPath);

        // Case B: Phiếu PDF cũ chưa có meta['original_png_path'] -> tự render trang PDF qua /v1/pdf/page và cache lại
        $legacyForm = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-LEGACY',
            'status' => 'ready',
            'created_by' => $manager->id,
        ]);
        Storage::disk('ocr')->put('uploads/legacy.pdf', '%PDF-1.4 fake');
        $legacyPage = LabelOcrPage::create([
            'form_id' => $legacyForm->id,
            'page_no' => 2,
            'original_path' => 'uploads/legacy.pdf',
            'aligned_path' => null,
            'status' => 'ready',
        ]);

        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$legacyForm->id}/pages/2/image?variant=original")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $cachedOrigPath = $legacyPage->fresh()->meta['original_png_path'] ?? null;
        $this->assertNotEmpty($cachedOrigPath);
        Storage::disk('ocr')->assertExists($cachedOrigPath);
    }

    private function sampleJpegBytes(): string
    {
        if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
            $im = imagecreatetruecolor(10, 10);
            ob_start();
            imagejpeg($im, null, 85);
            imagedestroy($im);
            $bytes = ob_get_clean();
            if (is_string($bytes) && str_starts_with($bytes, "\xFF\xD8\xFF")) {
                return $bytes;
            }
        }

        // Minimal 1x1 JPEG fallback if GD is unavailable
        return base64_decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=',
            true
        );
    }

    public function test_process_ocr_page_accepts_compact_jpeg_aligned_payload_and_is_idempotent_on_retry(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2010');
        $jpegBytes = $this->sampleJpegBytes();
        $origPngBytes = $this->samplePngBytes();

        Http::fake([
            '*/v1/process' => Http::response([
                'pages' => [
                    [
                        'template_id' => 'b1',
                        'template_version' => '1.0',
                        'page_no' => 1,
                        'confidence' => 0.96,
                        'needs_assignment' => false,
                        'align_score' => 0.95,
                        'original_png_b64' => '',
                        'aligned_png_b64' => base64_encode($jpegBytes),
                        'fields' => [
                            ['field_key' => 'c01.ho_ten', 'ocr_text' => 'Nguyễn Văn An', 'ocr_conf' => 0.94],
                        ],
                    ],
                    [
                        'template_id' => 'b1',
                        'template_version' => '1.0',
                        'page_no' => 2,
                        'confidence' => 0.94,
                        'needs_assignment' => false,
                        'align_score' => 0.95,
                        'original_png_b64' => '',
                        'aligned_png_b64' => base64_encode($jpegBytes),
                        'fields' => [
                            ['field_key' => 'c09.tra_loi', 'ocr_text' => 'Đốm nâu ở cuống', 'ocr_conf' => 0.91],
                        ],
                    ],
                ],
                'usage' => ['calls' => 2, 'images' => 2],
            ], 200),
            '*/v1/pdf/page' => Http::response($origPngBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        $pdf = UploadedFile::fake()->create('compact_multi.pdf', 120, 'application/pdf');
        $res = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$pdf],
                'template_hint' => 'b1',
            ])
            ->assertCreated();

        $formId = (int) $res->json('forms.0.id');
        $jobId = (int) $res->json('jobs.0.id');
        $pages = LabelOcrPage::where('form_id', $formId)->orderBy('page_no')->get();
        $this->assertCount(2, $pages);
        $this->assertStringEndsWith('.jpg', (string) $pages[0]->aligned_path);
        $this->assertStringEndsWith('.jpg', (string) $pages[1]->aligned_path);
        Storage::disk('ocr')->assertExists((string) $pages[0]->aligned_path);
        Storage::disk('ocr')->assertExists((string) $pages[1]->aligned_path);

        // Page 2 has no PII -> serves stored compact JPEG directly as image/jpeg
        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/2/image?variant=aligned")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        // Page 1 has PII and manager lacks canViewPii -> GD redacts the JPEG and serves PNG
        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/1/image?variant=aligned")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Lazy original rendering via /v1/pdf/page works even when original_png_b64 was omitted
        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/2/image?variant=original")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Simulating queue retry must not create duplicate pages for page 2
        ProcessOcrPage::dispatchSync($jobId, $formId, $pages[0]->id, 'b1');
        $this->assertSame(2, LabelOcrPage::where('form_id', $formId)->count());
    }

    public function test_live_ocr_progress_reviewed_fields_progress_and_custom_upload_defaults(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '2011');
        $managerA = $this->createUserWithRole('manager', 'Cán bộ A', '2012');
        $managerB = $this->createUserWithRole('manager', 'Cán bộ B', '2013');

        $localModel = \App\Models\Labeling\Ocr\LabelOcrModel::where('kind', 'local')->where('enabled', true)->firstOrFail();
        $llamaModel = \App\Models\Labeling\Ocr\LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $llamaModel->update(['enabled' => true, 'secret' => 'llx-test-secret']);

        // 1. Manager A lưu mặc định cá nhân
        $this->actingAs($managerA)
            ->postJson('/labeler/ocr/upload-defaults', [
                'template_id' => 'b1',
                'model_id' => $localModel->id,
                'apply_global' => true, // manager thường không được ghi global
            ])
            ->assertOk()
            ->assertJsonPath('scope', 'user')
            ->assertJsonPath('defaults.template_id', 'b1')
            ->assertJsonPath('defaults.model_id', $localModel->id);

        $indexHtmlA = (string) $this->actingAs($managerA)->get('/labeler/ocr')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="b1"[^>]*selected/', $indexHtmlA);
        $this->assertMatchesRegularExpression('/value="' . $localModel->id . '"[^>]*selected/', $indexHtmlA);

        // Đặt lại mặc định cá nhân
        $this->actingAs($managerA)
            ->postJson('/labeler/ocr/upload-defaults', [
                'template_id' => 'auto',
                'model_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('defaults.is_custom', false);

        // 2. Admin bật online & lưu mặc định chung cho cả hệ thống
        $this->actingAs($admin)
            ->post('/labeler/ocr/models/toggle-online', ['allow' => '1'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->postJson('/labeler/ocr/upload-defaults', [
                'template_id' => 'b1',
                'model_id' => $llamaModel->id,
                'apply_global' => true,
            ])
            ->assertOk()
            ->assertJsonPath('scope', 'global')
            ->assertJsonPath('defaults.template_id', 'b1')
            ->assertJsonPath('defaults.model_id', $llamaModel->id);

        // Manager B chưa đặt cấu hình riêng -> tự kế thừa mặc định chung của Admin
        $indexHtmlB = (string) $this->actingAs($managerB)->get('/labeler/ocr')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="b1"[^>]*selected/', $indexHtmlB);
        $this->assertMatchesRegularExpression('/value="' . $llamaModel->id . '"[^>]*selected/', $indexHtmlB);

        // 3. Tiến độ trực tiếp từ Python /v1/progress + tiến độ đối soát (edited + unreviewed 0/N)
        $formEdited = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-PROG-50',
            'status' => 'ready',
            'created_by' => $managerB->id,
        ]);
        LabelOcrPage::create([
            'form_id' => $formEdited->id,
            'page_no' => 1,
            'original_path' => 'uploads/p1.png',
            'status' => 'ready',
        ]);
        LabelOcrField::create([
            'form_id' => $formEdited->id,
            'page_no' => 1,
            'field_key' => 'c01.ho_ten',
            'value' => 'Đã sửa',
            'status' => 'edited',
        ]);
        LabelOcrField::create([
            'form_id' => $formEdited->id,
            'page_no' => 1,
            'field_key' => 'c09.tra_loi',
            'value' => 'Chờ duyệt',
            'status' => 'pending',
        ]);

        // Màn hình đối soát tự chọn sẵn model mặc định đã lưu
        $wsHtml = (string) $this->actingAs($managerB)->get("/labeler/ocr/forms/{$formEdited->id}")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="' . $llamaModel->id . '"[^>]*selected/', $wsHtml);

        $formZero = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-PROG-ZERO',
            'status' => 'ready',
            'created_by' => $managerB->id,
        ]);
        LabelOcrPage::create([
            'form_id' => $formZero->id,
            'page_no' => 1,
            'original_path' => 'uploads/p2.png',
            'status' => 'ready',
        ]);
        LabelOcrField::create([
            'form_id' => $formZero->id,
            'page_no' => 1,
            'field_key' => 'c01.ho_ten',
            'value' => 'A',
            'status' => 'pending',
        ]);
        LabelOcrField::create([
            'form_id' => $formZero->id,
            'page_no' => 1,
            'field_key' => 'c09.tra_loi',
            'value' => 'B',
            'status' => 'pending',
        ]);

        $formRunning = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-LIVE-RUN',
            'status' => 'processing',
            'created_by' => $managerB->id,
        ]);
        $runningPage = LabelOcrPage::create([
            'form_id' => $formRunning->id,
            'page_no' => 1,
            'original_path' => 'uploads/run.pdf',
            'status' => 'processing',
        ]);
        $activeJob = \App\Models\Labeling\Ocr\LabelOcrJob::create([
            'model_id' => $llamaModel->id,
            'scope' => 'page',
            'target_ids' => [$runningPage->id],
            'status' => 'processing',
            'progress' => 15,
            'created_by' => $managerB->id,
        ]);

        Http::fake([
            '*/v1/health' => Http::response(['ok' => true], 200),
            '*/v1/progress*' => Http::response([
                'jobs' => [
                    (string) $activeJob->id => [
                        'progress' => 62,
                        'stage' => 'Đang OCR trang 4/7...',
                        'pages_done' => 4,
                        'total_pages' => 7,
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($managerB)
            ->getJson('/labeler/ocr/progress')
            ->assertOk()
            ->assertJsonPath('active_count', 1)
            ->assertJsonPath('jobs.0.progress', 62)
            ->assertJsonPath('jobs.0.stage', 'Đang OCR trang 4/7...')
            ->assertJsonPath('jobs.0.pages_done', 4)
            ->assertJsonPath('jobs.0.total_pages', 7);

        $this->actingAs($managerB)
            ->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('50%')
            ->assertSee('0/2')
            ->assertSee('OCR 62% (4/7)');
    }

    public function test_admin_can_create_edit_delete_custom_template_import_docx_assign_default_model_and_run_freeform_ocr(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);

        $admin = $this->createUserWithRole('admin', 'Quản trị', '2014');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2015');

        $localModel = \App\Models\Labeling\Ocr\LabelOcrModel::where('kind', 'local')->where('enabled', true)->firstOrFail();
        $llamaModel = \App\Models\Labeling\Ocr\LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $llamaModel->update(['enabled' => true, 'secret' => 'llx-custom-tpl-test']);

        Http::fake([
            '*/v1/health' => Http::response(['ok' => true], 200),
            '*/v1/templates/parse-docx' => Http::response([
                'success' => true,
                'template' => [
                    'template_id' => 'ks_custom_docx',
                    'version' => '1.0',
                    'kind' => 'questionnaire',
                    'title' => 'Phiếu khảo sát từ Word',
                    'audience' => 'Nông dân',
                    'pages' => 1,
                    'fields' => [
                        ['id' => 'c01.ho_ten', 'page' => 1, 'question' => 'Câu 1', 'label' => 'Họ tên', 'type' => 'text_line', 'pii' => true],
                    ],
                ],
            ], 200),
            '*/v1/templates' => Http::response(['templates' => []], 200),
            '*/v1/process' => Http::response([
                'pages' => [
                    [
                        'template_id' => 'freeform',
                        'template_version' => '1.0',
                        'page_no' => 1,
                        'confidence' => 0.95,
                        'needs_assignment' => false,
                        'align_score' => 0.97,
                        'is_real_scan' => true,
                        'aligned_png_b64' => base64_encode($this->samplePngBytes()),
                        'field_bboxes' => ['p01.noi_dung' => [0.04, 0.05, 0.9, 0.88]],
                        'fields' => [
                            [
                                'field_key' => 'p01.noi_dung',
                                'ocr_text' => 'Văn bản OCR tự do trang 1',
                                'ocr_conf' => null,
                                'bbox_norm' => [0.04, 0.05, 0.9, 0.88],
                                'words' => [],
                            ],
                        ],
                    ],
                ],
                'usage' => ['calls' => 1, 'images' => 1],
            ], 200),
        ]);

        // Manager không được tạo mẫu custom
        $this->actingAs($manager)
            ->postJson('/labeler/ocr/templates', [
                'template_id' => 'forbidden_tpl',
                'title' => 'Test',
                'kind' => 'questionnaire',
                'pages' => 1,
            ])
            ->assertForbidden();

        // Admin import thử từ .docx
        $docxFile = UploadedFile::fake()->create('ks_custom.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-docx', ['file' => $docxFile])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('template.template_id', 'ks_custom_docx');

        // Admin tạo loại phiếu custom + gán mô hình mặc định
        $createRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates', [
                'template_id' => 'ks_custom_01',
                'title' => 'Phiếu khảo sát custom',
                'audience' => 'Hộ trồng cam',
                'kind' => 'questionnaire',
                'pages' => 2,
                'default_model_id' => $localModel->id,
                'fields_json' => json_encode([
                    ['id' => 'c01.ten_ho', 'page' => 1, 'question' => 'Câu 1', 'label' => 'Tên chủ hộ', 'type' => 'text_line', 'pii' => true],
                    ['id' => 'c02.danh_gia', 'page' => 2, 'question' => 'Câu 2', 'label' => 'Mức độ', 'type' => 'checkbox_group', 'options_text' => 'Tốt, Trung bình'],
                ]),
            ])
            ->assertCreated();

        $tplDbId = (int) $createRes->json('template.id');
        $this->assertDatabaseHas('label_ocr_templates', ['template_id' => 'ks_custom_01', 'title' => 'Phiếu khảo sát custom']);
        $this->assertDatabaseHas('label_ocr_model_defaults', ['template_id' => 'ks_custom_01', 'field_type' => 'text_block', 'model_id' => $localModel->id]);

        // Xuất hiện ngay trong dropdown loại phiếu ở /labeler/ocr và /labeler/ocr/templates
        $this->actingAs($manager)
            ->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('KS_CUSTOM_01')
            ->assertSee('OCR tự do (không cần mẫu)');

        // Admin sửa câu hỏi + đổi mô hình mặc định sang LlamaParse
        $this->actingAs($admin)
            ->putJson("/labeler/ocr/templates/{$tplDbId}", [
                'title' => 'Phiếu khảo sát custom (v2)',
                'audience' => 'Hợp tác xã',
                'kind' => 'questionnaire',
                'pages' => 2,
                'default_model_id' => $llamaModel->id,
                'fields_json' => json_encode([
                    ['id' => 'c01.ten_ho', 'page' => 1, 'question' => 'Câu 1', 'label' => 'Tên chủ hộ', 'type' => 'text_line', 'pii' => true],
                    ['id' => 'c02.danh_gia', 'page' => 2, 'question' => 'Câu 2', 'label' => 'Mức độ', 'type' => 'checkbox_group', 'options_text' => 'Tốt, Trung bình'],
                    ['id' => 'c03.ghi_chu', 'page' => 2, 'question' => 'Câu 3', 'label' => 'Ghi chú thêm', 'type' => 'text_block', 'verbatim' => true],
                ]),
            ])
            ->assertOk();

        $this->assertDatabaseHas('label_ocr_model_defaults', ['template_id' => 'ks_custom_01', 'field_type' => 'text_block', 'model_id' => $llamaModel->id]);

        // Đồng bộ mẫu hệ thống không ghi đè mẫu custom
        $this->actingAs($admin)->post('/labeler/ocr/templates/sync')->assertRedirect();
        $this->assertDatabaseHas('label_ocr_templates', ['id' => $tplDbId, 'title' => 'Phiếu khảo sát custom (v2)']);

        // OCR tự do (freeform) hoạt động không cần template trong DB
        $img = UploadedFile::fake()->image('scan_freeform.png', 120, 160);
        $ffRes = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$img],
                'template_hint' => 'freeform',
            ])
            ->assertCreated();

        $ffFormId = (int) $ffRes->json('forms.0.id');
        $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$ffFormId}/data")
            ->assertOk()
            ->assertJsonPath('fields.0.field_key', 'p01.noi_dung')
            ->assertJsonPath('fields.0.label', 'Nội dung OCR tự do (Trang 1)');

        // Xóa mẫu custom -> dọn luôn model default tương ứng
        $this->actingAs($admin)
            ->deleteJson("/labeler/ocr/templates/{$tplDbId}")
            ->assertOk();

        $this->assertDatabaseMissing('label_ocr_templates', ['id' => $tplDbId]);
        $this->assertDatabaseMissing('label_ocr_model_defaults', ['template_id' => 'ks_custom_01']);
    }

    public function test_security_idor_job_delete_pii_marks_markdown_and_export_preview(): void
    {
        Storage::fake('ocr');
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị', '2090');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '2091');

        // 1. Custom roster template whose code does NOT start with "ds"
        LabelOcrTemplate::create([
            'template_id' => 'bang_ky_nhan',
            'version' => '1.0',
            'kind' => 'roster',
            'title' => 'Bảng ký nhận tuỳ biến',
            'pages' => 1,
            'schema' => ['fields' => []],
        ]);

        $rosterForm = LabelOcrForm::create([
            'template_id' => 'ds5_b3',
            'template_version' => '1.0',
            'code' => 'DS5-SEC-01',
            'status' => 'error',
            'created_by' => $admin->id,
        ]);
        $rosterPage = LabelOcrPage::create([
            'form_id' => $rosterForm->id,
            'page_no' => 1,
            'original_path' => 'uploads/ds5_sec.png',
            'status' => 'error',
        ]);
        $rosterJob = \App\Models\Labeling\Ocr\LabelOcrJob::create([
            'scope' => 'page',
            'target_ids' => [$rosterPage->id],
            'status' => 'failed',
            'progress' => 15,
            'error' => 'Lỗi nhạy cảm DS5-SEC-01',
            'created_by' => $admin->id,
        ]);

        $customRosterForm = LabelOcrForm::create([
            'template_id' => 'bang_ky_nhan',
            'template_version' => '1.0',
            'code' => 'BKN-01',
            'status' => 'error',
            'created_by' => $admin->id,
        ]);
        $customRosterPage = LabelOcrPage::create([
            'form_id' => $customRosterForm->id,
            'page_no' => 1,
            'original_path' => 'uploads/bkn.png',
            'status' => 'error',
        ]);
        $customRosterJob = \App\Models\Labeling\Ocr\LabelOcrJob::create([
            'scope' => 'page',
            'target_ids' => [$customRosterPage->id],
            'status' => 'failed',
            'progress' => 15,
            'error' => 'Lỗi bảng ký nhận tuỳ biến',
            'created_by' => $admin->id,
        ]);

        Http::fake(['*/v1/health' => Http::response(['ok' => true], 200)]);

        // Non-PII manager cannot view custom roster or delete roster jobs (IDOR blocked)
        $this->actingAs($manager)->get("/labeler/ocr/forms/{$customRosterForm->id}")->assertForbidden();
        $this->actingAs($manager)->deleteJson("/labeler/ocr/jobs/{$rosterJob->id}")->assertForbidden();
        $this->actingAs($manager)->deleteJson("/labeler/ocr/jobs/{$customRosterJob->id}")->assertForbidden();
        $this->assertDatabaseHas('label_ocr_jobs', ['id' => $rosterJob->id]);
        $this->assertDatabaseHas('label_ocr_jobs', ['id' => $customRosterJob->id]);

        // Non-PII manager does not see roster job errors in /labeler/ocr or /labeler/ocr/progress
        $this->actingAs($manager)
            ->get('/labeler/ocr')
            ->assertOk()
            ->assertDontSee('Lỗi nhạy cảm DS5-SEC-01')
            ->assertDontSee('Lỗi bảng ký nhận tuỳ biến');

        $progressRes = $this->actingAs($manager)
            ->getJson('/labeler/ocr/progress')
            ->assertOk();
        $returnedJobIds = collect($progressRes->json('jobs'))->pluck('id')->all();
        $this->assertNotContains($rosterJob->id, $returnedJobIds);
        $this->assertNotContains($customRosterJob->id, $returnedJobIds);

        // 2. PII marks (comment, resolve, delete), page markdown, and export preview masking
        $b1Form = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-SEC-01',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        LabelOcrPage::create([
            'form_id' => $b1Form->id,
            'page_no' => 1,
            'original_path' => 'uploads/b1_sec.png',
            'status' => 'ready',
            'meta' => [
                'markdown' => 'Họ tên: Nguyễn Văn Bí Mật | Thôn 3',
            ],
        ]);
        $piiField = LabelOcrField::create([
            'form_id' => $b1Form->id,
            'field_key' => 'c01.ho_ten',
            'page_no' => 1,
            'value' => 'Nguyễn Văn Bí Mật',
            'ocr_text' => 'Nguyễn Văn Bí Mật',
            'status' => 'pending',
        ]);
        $piiMark = LabelOcrMark::create([
            'form_id' => $b1Form->id,
            'field_id' => $piiField->id,
            'color' => 'red',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($manager)->postJson("/labeler/ocr/marks/{$piiMark->id}/comments", ['body' => 'Thử'])->assertForbidden();
        $this->actingAs($manager)->patchJson("/labeler/ocr/marks/{$piiMark->id}/resolve")->assertForbidden();
        $this->actingAs($manager)->deleteJson("/labeler/ocr/marks/{$piiMark->id}")->assertForbidden();
        $this->assertDatabaseHas('label_ocr_marks', ['id' => $piiMark->id]);

        // /data omits page markdown for non-PII manager, returns it for admin
        $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$b1Form->id}/data")
            ->assertOk()
            ->assertJsonPath('pages.0.meta.markdown', null);

        $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$b1Form->id}/data")
            ->assertOk()
            ->assertJsonPath('pages.0.meta.markdown', 'Họ tên: Nguyễn Văn Bí Mật | Thôn 3');

        // /export masks PII preview field for non-PII manager
        $this->actingAs($manager)
            ->get('/labeler/ocr/export')
            ->assertOk()
            ->assertDontSee('Nguyễn Văn Bí Mật');
    }

    public function test_batch_progress_returns_all_active_jobs_form_snapshots_and_distinguishes_queued_vs_processing(): void
    {
        Storage::fake('ocr');
        $this->seed(OcrModelSeeder::class);
        $this->seedB1Template();

        $admin = $this->createUserWithRole('admin', 'Quản trị Batch', '2095');
        $manager = $this->createUserWithRole('manager', 'Cán bộ Batch', '2096');

        $completedForms = [];
        for ($i = 1; $i <= 3; $i++) {
            $f = LabelOcrForm::create([
                'template_id' => 'b1',
                'template_version' => '1.0',
                'code' => "B1-DONE-0{$i}",
                'status' => 'ready',
                'created_by' => $manager->id,
            ]);
            $p1 = LabelOcrPage::create([
                'form_id' => $f->id,
                'page_no' => 1,
                'original_path' => "uploads/done_{$i}.pdf",
                'status' => 'ready',
            ]);
            LabelOcrPage::create([
                'form_id' => $f->id,
                'page_no' => 2,
                'original_path' => "uploads/done_{$i}.pdf",
                'status' => 'ready',
            ]);
            LabelOcrField::create([
                'form_id' => $f->id,
                'page_no' => 1,
                'field_key' => 'c09.tra_loi',
                'value' => 'Nội dung mẫu',
                'status' => 'pending',
            ]);
            \App\Models\Labeling\Ocr\LabelOcrJob::create([
                'scope' => 'page',
                'target_ids' => [$p1->id],
                'status' => 'completed',
                'progress' => 100,
                'created_by' => $manager->id,
            ]);
            $completedForms[] = $f;
        }

        $failedForm = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-FAIL-01',
            'status' => 'error',
            'created_by' => $manager->id,
        ]);
        $failedPage = LabelOcrPage::create([
            'form_id' => $failedForm->id,
            'page_no' => 1,
            'original_path' => 'uploads/fail.pdf',
            'status' => 'error',
        ]);
        \App\Models\Labeling\Ocr\LabelOcrJob::create([
            'scope' => 'page',
            'target_ids' => [$failedPage->id],
            'status' => 'failed',
            'progress' => 15,
            'error' => 'Timeout khi gọi OCR',
            'created_by' => $manager->id,
        ]);

        $processingForm = LabelOcrForm::create([
            'template_id' => 'b1',
            'template_version' => '1.0',
            'code' => 'B1-RUN-01',
            'status' => 'processing',
            'created_by' => $manager->id,
        ]);
        $processingPage = LabelOcrPage::create([
            'form_id' => $processingForm->id,
            'page_no' => 1,
            'original_path' => 'uploads/running.pdf',
            'status' => 'processing',
        ]);
        $processingJob = \App\Models\Labeling\Ocr\LabelOcrJob::create([
            'scope' => 'page',
            'target_ids' => [$processingPage->id],
            'status' => 'processing',
            'progress' => 15,
            'created_by' => $manager->id,
        ]);

        // 11 queued jobs -> tổng 12 active + 3 completed + 1 failed = 16 jobs (vượt xa giới hạn 10 cũ)
        $queuedForms = [];
        for ($i = 1; $i <= 11; $i++) {
            $qf = LabelOcrForm::create([
                'template_id' => 'b1',
                'template_version' => '1.0',
                'code' => sprintf('B1-WAIT-%02d', $i),
                'status' => 'pending',
                'created_by' => $manager->id,
            ]);
            $qp = LabelOcrPage::create([
                'form_id' => $qf->id,
                'page_no' => 1,
                'original_path' => "uploads/wait_{$i}.pdf",
                'status' => 'pending',
            ]);
            \App\Models\Labeling\Ocr\LabelOcrJob::create([
                'scope' => 'page',
                'target_ids' => [$qp->id],
                'status' => 'queued',
                'progress' => 0,
                'created_by' => $manager->id,
            ]);
            $queuedForms[] = $qf;
        }

        // Phiếu danh sách PII không được lộ khi manager truyền trực tiếp form_ids
        $rosterForm = LabelOcrForm::create([
            'template_id' => 'ds5_b3',
            'template_version' => '1.0',
            'code' => 'DS5-HIDDEN',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        Http::fake([
            '*/v1/health' => Http::response(['ok' => true], 200),
            '*/v1/progress*' => Http::response([
                'jobs' => [
                    (string) $processingJob->id => [
                        'progress' => 52,
                        'stage' => 'Đang OCR trang 3/7...',
                        'pages_done' => 3,
                        'total_pages' => 7,
                    ],
                ],
            ], 200),
        ]);

        $requestedIds = implode(',', [
            $completedForms[0]->id,
            $failedForm->id,
            $processingForm->id,
            $queuedForms[10]->id,
            $rosterForm->id,
        ]);

        $res = $this->actingAs($manager)
            ->getJson("/labeler/ocr/progress?form_ids={$requestedIds}")
            ->assertOk()
            ->assertJsonPath('active_count', 12)
            ->assertJsonPath('jobs.0.id', $processingJob->id)
            ->assertJsonPath('jobs.0.progress', 52)
            ->assertJsonPath('jobs.0.pages_done', 3)
            ->assertJsonPath('jobs.0.total_pages', 7)
            ->assertJsonPath('status_counts.pending', 12)
            ->assertJsonPath('status_counts.ready', 3)
            ->assertJsonPath('status_counts.error', 1)
            ->assertJsonPath('status_counts.all', 16)
            ->assertJsonPath("forms.{$completedForms[0]->id}.status", 'ready')
            ->assertJsonPath("forms.{$completedForms[0]->id}.status_label", 'Đang đối soát')
            ->assertJsonPath("forms.{$completedForms[0]->id}.pages_count", 2)
            ->assertJsonPath("forms.{$completedForms[0]->id}.fields_count", 1)
            ->assertJsonPath("forms.{$failedForm->id}.status", 'error')
            ->assertJsonPath("forms.{$failedForm->id}.error", 'Timeout khi gọi OCR');

        $jobsPayload = collect($res->json('jobs'));
        $this->assertCount(16, $jobsPayload);
        $queuedItems = $jobsPayload->where('status', 'queued');
        $this->assertCount(11, $queuedItems);
        $this->assertTrue($queuedItems->every(fn ($j) => $j['progress'] === 0 && $j['stage'] === 'Đang chờ hàng đợi...'));

        // Non-PII manager không nhận được snapshot của phiếu roster dù truyền form_ids trực tiếp
        $this->assertArrayNotHasKey((string) $rosterForm->id, $res->json('forms') ?? []);

        // Kiểm tra SSR /labeler/ocr phân biệt Chờ lượt, Đang OCR 52% (3/7), Lỗi OCR và ẩn phần dư hàng đợi
        $html = (string) $this->actingAs($manager)->get('/labeler/ocr')->assertOk()->getContent();
        $this->assertStringContainsString('OCR 52% (3/7)', $html);
        $this->assertStringContainsString('Chờ lượt', $html);
        $this->assertStringContainsString('Lỗi OCR', $html);
        $this->assertStringContainsString('tác vụ khác đang chờ trong hàng đợi', $html);
        $this->assertStringNotContainsString('OCR 15%', $html);
    }
}
