<?php

namespace Tests\Feature\Ocr;

use App\Models\Account\Role;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\User;
use Database\Seeders\OcrModelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class OcrFreeformAndDocxTest extends TestCase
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
        $img = imagecreatetruecolor(240, 320);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, 239, 319, $white);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /**
     * Tạo tệp .docx thật bằng ZipArchive (tương tự python-docx/LibreOffice nơi finfo nhận diện application/octet-stream).
     */
    private function createRealDocxFile(string $filename, string $documentXml): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'ocr_docx_');
        $docxPath = $tmpPath . '.docx';
        @unlink($tmpPath);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($docxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        // Đặt word/document.xml trước [Content_Types].xml để tái hiện đúng trường hợp finfo trả application/octet-stream
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>'
        );
        $zip->close();

        return new UploadedFile($docxPath, $filename, 'application/octet-stream', null, true);
    }

    public function test_parse_docx_accepts_octet_stream_zip_docx_extracts_filled_fields_and_tables_and_rejects_fake_docx(): void
    {
        $admin = $this->createUserWithRole('admin', 'Quản trị', '3001');

        $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>PHIẾU KHẢO SÁT HỘ TRỒNG VẢI</w:t></w:r></w:p>
    <w:p><w:r><w:t>Họ và tên: Nguyễn Văn A</w:t></w:r></w:p>
    <w:p><w:r><w:t>Số điện thoại: 0912345678</w:t></w:r></w:p>
    <w:p><w:r><w:t>Câu 1. Giống vải chủ yếu đang trồng?</w:t></w:r></w:p>
    <w:p><w:r><w:t>Câu 2. Đánh giá năng suất vụ vừa rồi</w:t></w:r></w:p>
    <w:p><w:r><w:t>☒ Tốt   ☐ Khá   ☐ Trung bình</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Loại sâu bệnh</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Hoạt chất</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Liều lượng</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Sâu đục cuống</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Emamectin</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>15g/bình</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
  </w:body>
</w:document>
XML;

        $realDocx = $this->createRealDocxFile('phieu-21-v2.docx', $documentXml);
        $docxPath = $realDocx->getPathname();

        // Giả lập dịch vụ Python trả về fallback noi_dung duy nhất (vì file đã điền sẵn giá trị sau dấu :)
        Http::fake([
            '*/v1/templates/parse-docx' => Http::response([
                'success' => true,
                'template' => [
                    'template_id' => 'phieu_21_v2',
                    'version' => '1.0',
                    'kind' => 'questionnaire',
                    'title' => 'phieu-21-v2',
                    'pages' => 1,
                    'fields' => [
                        ['id' => 'noi_dung', 'page' => 1, 'question' => 'Nội dung', 'label' => 'Nội dung phiếu', 'type' => 'text_block'],
                    ],
                ],
            ], 200),
        ]);

        try {
            $res = $this->actingAs($admin)
                ->postJson('/labeler/ocr/templates/parse-docx', ['file' => $realDocx])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('template.title', 'PHIẾU KHẢO SÁT HỘ TRỒNG VẢI');

            $fields = collect($res->json('template.fields'));
            $this->assertTrue($fields->contains(fn ($f) => ($f['label'] ?? '') === 'Họ và tên' && ! empty($f['pii'])));
            $this->assertTrue($fields->contains(fn ($f) => ($f['label'] ?? '') === 'Số điện thoại' && ($f['type'] ?? '') === 'phone'));
            $this->assertTrue($fields->contains(fn ($f) => ($f['type'] ?? '') === 'checkbox_group' && count($f['options'] ?? []) === 3));

            $tableField = $fields->firstWhere('type', 'table');
            $this->assertNotNull($tableField);
            $this->assertCount(2, $tableField['columns']);
            $this->assertCount(1, $tableField['rows']);

            // Lưu mẫu phiếu mới -> giữ nguyên columns & rows của bảng
            $storeRes = $this->actingAs($admin)
                ->postJson('/labeler/ocr/templates', [
                    'template_id' => 'phieu_21_v2',
                    'title' => 'Phiếu khảo sát 21',
                    'kind' => 'questionnaire',
                    'pages' => 1,
                    'fields_json' => json_encode($fields->all(), JSON_UNESCAPED_UNICODE),
                ])
                ->assertCreated();

            $savedFields = collect($storeRes->json('template.schema.fields'));
            $savedTable = $savedFields->firstWhere('type', 'table');
            $this->assertNotNull($savedTable);
            $this->assertCount(2, $savedTable['columns']);
            $this->assertCount(1, $savedTable['rows']);
        } finally {
            @unlink($docxPath);
        }

        // Tệp văn bản thuần đổi đuôi thành .docx phải bị từ chối 422
        $fakeDocx = UploadedFile::fake()->createWithContent('fake.docx', 'Not a real docx archive');
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-docx', ['file' => $fakeDocx])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_freeform_ocr_automatically_generates_structured_form_fields_reocr_and_save_template(): void
    {
        Storage::fake('ocr');
        config(['services.ocr.queue_connection' => 'sync']);
        $this->seed(OcrModelSeeder::class);

        $admin = $this->createUserWithRole('admin', 'Quản trị', '3002');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '3003');

        $llamaModel = LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $llamaModel->update(['enabled' => true, 'secret' => 'llx-freeform-test']);

        $markdown = implode("\n", [
            '# PHIẾU KHẢO SÁT CÂY VẢI',
            'Mã phiếu: KS-21',
            'Họ và tên: Trần Thị B',
            'Địa điểm: Thôn Đông, Tiên Du',
            '',
            '**Câu 1. Diện tích trồng:** 3,5 sào',
            '',
            '**Câu 2. Đánh giá năng suất:**',
            '- [x] Tốt',
            '- [ ] Trung bình',
            '- [ ] Kém',
            '',
            '| Loại sâu | Thuốc | Liều lượng |',
            '|---|---|---|',
            '| Sâu cuống | Emamectin | 15g |',
        ]);

        // Tạo word grounding khớp một số từ trên trang
        $words = [
            ['text' => 'Trần', 'bbox_norm' => [0.25, 0.15, 0.08, 0.03], 'grounding' => 'word', 'variant' => 'aligned'],
            ['text' => 'Thị', 'bbox_norm' => [0.34, 0.15, 0.06, 0.03], 'grounding' => 'word', 'variant' => 'aligned'],
            ['text' => 'B', 'bbox_norm' => [0.41, 0.15, 0.03, 0.03], 'grounding' => 'word', 'variant' => 'aligned'],
            ['text' => 'Emamectin', 'bbox_norm' => [0.45, 0.72, 0.16, 0.03], 'grounding' => 'word', 'variant' => 'aligned'],
        ];

        $reocrRequests = [];

        Http::fake([
            '*/v1/process' => Http::response([
                'pages' => [
                    [
                        'template_id' => 'freeform',
                        'template_version' => '1.0',
                        'page_no' => 1,
                        'confidence' => 0.95,
                        'needs_assignment' => false,
                        'align_score' => 0.99,
                        'is_real_scan' => true,
                        'aligned_png_b64' => base64_encode($this->samplePngBytes()),
                        'page_markdown' => $markdown,
                        'field_bboxes' => ['p01.noi_dung' => [0.03, 0.03, 0.94, 0.94]],
                        'fields' => [
                            [
                                'field_key' => 'p01.noi_dung',
                                'page_no' => 1,
                                'type' => 'text_block',
                                'ocr_text' => $markdown,
                                'ocr_conf' => null,
                                'bbox_norm' => [0.03, 0.03, 0.94, 0.94],
                                'words' => $words,
                            ],
                        ],
                    ],
                ],
                'usage' => ['calls' => 1, 'images' => 1],
            ], 200),
            '*/v1/ocr' => function (HttpClientRequest $req) use (&$reocrRequests) {
                $reocrRequests[] = $req->body();

                return Http::response([
                    'results' => [
                        [
                            'field_key' => 'p01.c01.dien_tich_trong',
                            'text' => '4,0 sào',
                            'conf' => 0.96,
                            'words' => [],
                            'latency_ms' => 120,
                        ],
                    ],
                    'usage' => ['calls' => 1, 'images' => 1],
                ], 200);
            },
        ]);

        $img = UploadedFile::fake()->image('scan_phieu_21.png', 240, 320);
        $uploadRes = $this->actingAs($admin)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$img],
                'template_hint' => 'freeform',
                'model_id' => $llamaModel->id,
            ])
            ->assertCreated();

        $formId = (int) $uploadRes->json('forms.0.id');
        $form = LabelOcrForm::findOrFail($formId);

        // Tự động gán mã phiếu & địa điểm, dựng auto_schema và KHÔNG còn trường raw markdown p01.noi_dung
        $this->assertSame('KS-21', $form->code);
        $this->assertSame('Thôn Đông, Tiên Du', $form->location);
        $this->assertNotEmpty($form->meta['auto_schema']['fields'] ?? []);
        $this->assertSame('PHIẾU KHẢO SÁT CÂY VẢI', $form->meta['auto_schema']['title'] ?? null);
        $this->assertDatabaseMissing('label_ocr_fields', ['form_id' => $formId, 'field_key' => 'p01.noi_dung']);

        // Admin xem dữ liệu workspace: nhận đủ các trường sạch (không chứa markdown **, |---|, - [x])
        $adminData = $this->actingAs($admin)
            ->getJson("/labeler/ocr/forms/{$formId}/data")
            ->assertOk()
            ->assertJsonPath('template.is_auto_generated', true)
            ->assertJsonPath('template.title', 'PHIẾU KHẢO SÁT CÂY VẢI');

        $wsFields = collect($adminData->json('fields'));
        $nameField = $wsFields->firstWhere('label', 'Họ và tên');
        $this->assertNotNull($nameField);
        $this->assertSame('Trần Thị B', $nameField['value']);
        $this->assertTrue($nameField['pii']);
        $this->assertIsArray($nameField['bbox_norm']);
        $this->assertCount(4, $nameField['bbox_norm']);

        $areaField = $wsFields->firstWhere('label', 'Diện tích trồng');
        $this->assertNotNull($areaField);
        $this->assertSame('Câu 1', $areaField['question']);
        $this->assertSame('3,5 sào', $areaField['value']);

        $cbField = $wsFields->firstWhere('type', 'checkbox_group');
        $this->assertNotNull($cbField);
        $this->assertSame('tot', $cbField['value']);
        $this->assertCount(3, $cbField['options']);
        $this->assertGreaterThan(0.2, (float) ($cbField['ink_ratios']['tot'] ?? 0));

        $drugCell = $wsFields->first(fn ($f) => str_contains((string) ($f['label'] ?? ''), 'Sâu cuống') && str_contains((string) ($f['label'] ?? ''), 'Thuốc'));
        $this->assertNotNull($drugCell);
        $this->assertSame('Emamectin', $drugCell['value']);

        // Manager xem đầy đủ trường Họ và tên (không che PII) và ảnh gốc không bị bôi đen
        $mgrData = $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$formId}/data")
            ->assertOk();
        $mgrName = collect($mgrData->json('fields'))->firstWhere('label', 'Họ và tên');
        $this->assertArrayNotHasKey('pii_masked', $mgrName);
        $this->assertSame('Trần Thị B', $mgrName['value']);

        $mgrImgRes = $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/1/image?variant=aligned")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->assertSame($this->samplePngBytes(), $mgrImgRes->getContent());

        // Re-OCR gửi template_id = 'freeform_structured' cùng schema các trường (không đổ toàn trang vào từng ô)
        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$formId}/reocr", [
                'model_id' => $llamaModel->id,
                'scope' => 'page',
                'page_no' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotEmpty($reocrRequests);
        $this->assertStringContainsString('freeform_structured', $reocrRequests[0]);

        // Manager bị chặn 403 khi gọi save-template; Admin lưu được thành mẫu phiếu tái sử dụng
        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$formId}/save-template", [
                'template_id' => 'mau_vai_21',
                'title' => 'Mẫu vải 21',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->postJson("/labeler/ocr/forms/{$formId}/save-template", [
                'template_id' => 'mau_vai_21',
                'title' => 'Mẫu khảo sát vải 21',
                'audience' => 'Hộ trồng vải',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('template.template_id', 'mau_vai_21');

        $this->assertDatabaseHas('label_ocr_templates', ['template_id' => 'mau_vai_21', 'title' => 'Mẫu khảo sát vải 21']);
        $this->assertSame('mau_vai_21', $form->fresh()->template_id);
    }

    public function test_legacy_freeform_markdown_form_can_be_extracted_into_structured_fields_in_one_click(): void
    {
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '3004');

        $form = LabelOcrForm::create([
            'template_id' => 'freeform',
            'template_version' => '1.0',
            'status' => 'ready',
            'created_by' => $manager->id,
            'meta' => ['source_filename' => 'phieu_cu.pdf'],
        ]);

        $rawMd = "# BÁO CÁO NHANH\nNgười báo cáo: Lê Văn C\n**Câu 1. Tình hình sâu bệnh:** Không phát sinh dịch hại.\n- [x] Bình thường\n- [ ] Cảnh báo";

        LabelOcrPage::create([
            'form_id' => $form->id,
            'page_no' => 1,
            'original_path' => 'uploads/legacy.png',
            'status' => 'ready',
            'meta' => [
                'markdown' => $rawMd,
                'field_bboxes' => ['p01.noi_dung' => [0.04, 0.04, 0.92, 0.92]],
            ],
        ]);

        LabelOcrField::create([
            'form_id' => $form->id,
            'field_key' => 'p01.noi_dung',
            'page_no' => 1,
            'value' => $rawMd,
            'ocr_text' => $rawMd,
            'status' => 'pending',
        ]);

        $this->actingAs($manager)
            ->postJson("/labeler/ocr/forms/{$form->id}/extract-fields")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('label_ocr_fields', ['form_id' => $form->id, 'field_key' => 'p01.noi_dung']);
        $this->assertNotEmpty($form->fresh()->meta['auto_schema']['fields'] ?? []);

        $fields = collect($this->actingAs($manager)->getJson("/labeler/ocr/forms/{$form->id}/data")->assertOk()->json('fields'));
        $this->assertGreaterThanOrEqual(3, $fields->count());
        $this->assertTrue($fields->contains(fn ($f) => ($f['label'] ?? '') === 'Người báo cáo' && ($f['value'] ?? '') === 'Lê Văn C'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['type'] ?? '') === 'checkbox_group' && ($f['value'] ?? '') === 'binh_thuong'));
    }

    public function test_parse_template_supports_markdown_including_numbered_questions_checkboxes_tables_and_rejects_binary_md(): void
    {
        $admin = $this->createUserWithRole('admin', 'Quản trị', '3005');

        $mdContent = implode("\n", [
            '# PHIẾU KHẢO SÁT CÂY ĂN QUẢ',
            'Đối tượng: Hợp tác xã',
            '',
            '1. Tên hợp tác xã: HTX Vải Lục Ngạn',
            '2. Quy mô diện tích: 15 ha',
            '3. Tiêu chuẩn sản xuất áp dụng:',
            '- [x] VietGAP',
            '- [ ] GlobalGAP',
            '- [ ] Hữu cơ',
            '',
            '| Loại cây | Diện tích | Sản lượng |',
            '|---|---|---|',
            '| Vải thiều | 10 ha | 80 tấn |',
        ]);

        $mdFile = UploadedFile::fake()->createWithContent('phieu_cay_an_qua.md', $mdContent);

        $res = $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-file', ['file' => $mdFile])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source_type', 'markdown')
            ->assertJsonPath('template.title', 'PHIẾU KHẢO SÁT CÂY ĂN QUẢ')
            ->assertJsonPath('template.audience', 'Hợp tác xã');

        $fields = collect($res->json('template.fields'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['question'] ?? '') === 'Câu 1' && ($f['label'] ?? '') === 'Tên hợp tác xã'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['question'] ?? '') === 'Câu 2' && ($f['type'] ?? '') === 'number'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['type'] ?? '') === 'checkbox_group' && count($f['options'] ?? []) === 3));

        $tbl = $fields->firstWhere('type', 'table');
        $this->assertNotNull($tbl);
        $this->assertCount(2, $tbl['columns']);
        $this->assertCount(1, $tbl['rows']);

        // Tệp nhị phân giả danh .md phải bị chặn 422
        $binaryMd = UploadedFile::fake()->createWithContent('bad.md', "\x00\x01\x02BINARY");
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-docx', ['file' => $binaryMd])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_parse_template_supports_pdf_structure_ocr_and_rejects_fake_pdf(): void
    {
        $this->seed(OcrModelSeeder::class);
        $admin = $this->createUserWithRole('admin', 'Quản trị', '3006');

        $llamaModel = LabelOcrModel::where('provider', 'llamaparse')->firstOrFail();
        $llamaModel->update(['enabled' => true, 'secret' => 'llx-pdf-tpl-test']);

        $capturedBodies = [];
        Http::fake([
            '*/v1/process' => function (HttpClientRequest $req) use (&$capturedBodies) {
                $capturedBodies[] = $req->body();

                return Http::response([
                    'pages' => [
                        [
                            'template_id' => 'freeform',
                            'template_version' => '1.0',
                            'page_no' => 1,
                            'page_markdown' => "# PHIẾU ĐIỀU TRA NÔNG HỘ\nĐối tượng: Hộ nông dân\nHọ và tên: Nguyễn Văn D\n**Câu 1. Số cây đang cho quả:** 120 cây",
                            'fields' => [
                                ['field_key' => 'p01.noi_dung', 'ocr_text' => "# PHIẾU ĐIỀU TRA NÔNG HỘ\nĐối tượng: Hộ nông dân\nHọ và tên: Nguyễn Văn D\n**Câu 1. Số cây đang cho quả:** 120 cây"],
                            ],
                        ],
                        [
                            'template_id' => 'freeform',
                            'template_version' => '1.0',
                            'page_no' => 2,
                            'page_markdown' => "**Câu 2. Kênh tiêu thụ chính:**\n- [x] Thương lái\n- [ ] Hợp tác xã\n- [ ] Bán lẻ",
                            'fields' => [
                                ['field_key' => 'p02.noi_dung', 'ocr_text' => "**Câu 2. Kênh tiêu thụ chính:**\n- [x] Thương lái\n- [ ] Hợp tác xã\n- [ ] Bán lẻ"],
                            ],
                        ],
                    ],
                    'usage' => ['calls' => 1, 'images' => 2],
                ], 200);
            },
        ]);

        $pdfFile = UploadedFile::fake()->createWithContent('mau_nong_ho.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        $res = $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-docx', [
                'file' => $pdfFile,
                'model_id' => $llamaModel->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source_type', 'pdf_ocr')
            ->assertJsonPath('template.title', 'PHIẾU ĐIỀU TRA NÔNG HỘ')
            ->assertJsonPath('template.audience', 'Hộ nông dân')
            ->assertJsonPath('template.pages', 2);

        $this->assertNotEmpty($capturedBodies);
        $this->assertStringContainsString('freeform', $capturedBodies[0]);

        $fields = collect($res->json('template.fields'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['page'] ?? 0) === 1 && ($f['label'] ?? '') === 'Họ và tên' && ! empty($f['pii'])));
        $this->assertTrue($fields->contains(fn ($f) => ($f['page'] ?? 0) === 1 && ($f['question'] ?? '') === 'Câu 1' && ($f['type'] ?? '') === 'number'));
        $this->assertTrue($fields->contains(fn ($f) => ($f['page'] ?? 0) === 2 && ($f['type'] ?? '') === 'checkbox_group' && count($f['options'] ?? []) === 3));

        // File giả đổi đuôi thành .pdf (không có chữ ký %PDF-) phải bị từ chối 422
        $fakePdf = UploadedFile::fake()->createWithContent('fake.pdf', 'plain text not a pdf');
        $this->actingAs($admin)
            ->postJson('/labeler/ocr/templates/parse-docx', ['file' => $fakePdf])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_direct_markdown_upload_creates_structured_form_immediately_while_still_rejecting_txt(): void
    {
        Storage::fake('ocr');
        $manager = $this->createUserWithRole('manager', 'Cán bộ', '3007');

        $md = implode("\n", [
            '# BIÊN BẢN KIỂM TRA VƯỜN VẢI',
            'Mã phiếu: BB-09',
            'Địa điểm: Xã Phì Điền',
            '**Câu 1. Đánh giá chung:**',
            '- [x] Đạt chuẩn',
            '- [ ] Cần bổ sung',
            '',
            '| Hạng mục | Kết quả | Ghi chú |',
            '|---|---|---|',
            '| Tưới tiêu | Ổn định | Đủ nước |',
        ]);

        $mdUpload = UploadedFile::fake()->createWithContent('bien_ban_09.md', $md);

        $uploadRes = $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$mdUpload],
                'template_hint' => 'freeform',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $formId = (int) $uploadRes->json('forms.0.id');
        $form = LabelOcrForm::findOrFail($formId);

        $this->assertSame('ready', $form->status);
        $this->assertSame('BB-09', $form->code);
        $this->assertSame('Xã Phì Điền', $form->location);
        $this->assertNotEmpty($form->meta['auto_schema']['fields'] ?? []);

        $wsData = $this->actingAs($manager)
            ->getJson("/labeler/ocr/forms/{$formId}/data")
            ->assertOk()
            ->assertJsonPath('template.is_auto_generated', true);

        $wsFields = collect($wsData->json('fields'));
        $this->assertTrue($wsFields->contains(fn ($f) => ($f['type'] ?? '') === 'checkbox_group' && ($f['value'] ?? '') === 'dat_chuan'));
        $this->assertTrue($wsFields->contains(fn ($f) => str_contains((string) ($f['label'] ?? ''), 'Tưới tiêu') && ($f['value'] ?? '') === 'Ổn định'));

        // Ảnh trang trắng nền vẫn trả 200 image/png để trình xem Konva không bị lỗi
        $this->actingAs($manager)
            ->get("/labeler/ocr/forms/{$formId}/pages/1/image?variant=aligned")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Tệp .txt vẫn bị từ chối 422 trên files.0
        $txtFile = UploadedFile::fake()->createWithContent('note.txt', 'Plain text file');
        $this->actingAs($manager)
            ->postJson('/labeler/ocr/upload', [
                'files' => [$txtFile],
                'template_hint' => 'freeform',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files.0');
    }
}
