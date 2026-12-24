<?php

namespace Tests\Feature\Ocr;

use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OcrRecomputeBoxesTest extends TestCase
{
    use RefreshDatabase;

    private LabelOcrForm $form;

    private LabelOcrPage $page;

    /** @var array<string, LabelOcrField> */
    private array $fields = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('ocr');

        LabelOcrTemplate::create([
            'template_id' => 'b2',
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => 'Phiếu B2',
            'pages' => 1,
            'schema' => ['fields' => [
                ['id' => 'c01.chuc_vu', 'page' => 1, 'question' => 'Câu 1', 'label' => 'Chức vụ', 'type' => 'text_line', 'bbox' => [100, 400, 600, 40]],
                ['id' => 'c04.tra_loi', 'page' => 1, 'question' => 'Câu 4', 'label' => 'Địa bàn', 'type' => 'text_line', 'bbox' => [100, 900, 900, 40]],
                ['id' => 'c05.tra_loi', 'page' => 1, 'question' => 'Câu 5', 'label' => 'Cây trồng', 'type' => 'text_line', 'bbox' => [100, 1000, 900, 40]],
            ]],
        ]);
        $llama = LabelOcrModel::create([
            'name' => 'LlamaParse', 'kind' => 'online', 'provider' => 'llamaparse',
            'config' => ['tier' => 'agentic'], 'secret' => 'llx-secret', 'enabled' => true,
        ]);

        $this->form = LabelOcrForm::create(['template_id' => 'b2', 'template_version' => '1.0', 'status' => 'review']);
        Storage::disk('ocr')->put('aligned/1/page_1.jpg', 'jpeg-bytes');
        $this->page = LabelOcrPage::create([
            'form_id' => $this->form->id, 'page_no' => 1, 'original_path' => 'uploads/b2.pdf',
            'aligned_path' => 'aligned/1/page_1.jpg', 'status' => 'ready',
            'meta' => ['markdown' => 'Câu 1 ... Chức vụ: lãnh đạo', 'field_bboxes' => ['c01.chuc_vu' => [0.1, 0.2, 0.3, 0.02]]],
        ]);

        $old = [['text' => 'lãnh', 'bbox_norm' => [0.559, 0.2, 0.03, 0.01], 'grounding' => 'word', 'variant' => 'aligned']];
        foreach ([
            'c01.chuc_vu' => ['lãnh đạo', 'lãnh đạo'],
            'c04.tra_loi' => ['Xã Lục Ngạn', 'xã Lục Ngạn, Bắc Giang'], // người dùng đã sửa
            'c05.tra_loi' => ['Vải thiều', 'Vải thiều'],
        ] as $key => [$ocr, $value]) {
            $this->fields[$key] = LabelOcrField::create([
                'form_id' => $this->form->id, 'field_key' => $key, 'page_no' => 1,
                'ocr_text' => $ocr, 'value' => $value, 'words' => $old,
                'ocr_model_id' => $llama->id, 'status' => 'pending',
            ]);
        }
        LabelOcrField::query()->update(['updated_at' => '2026-12-01 08:00:00']);
    }

    private function word(string $text, float $x): array
    {
        return ['text' => $text, 'bbox_norm' => [$x, 0.2, 0.04, 0.01], 'grounding' => 'word'];
    }

    private function fakeService(array $ocrResponse, int $status = 200, array $features = ['reuse_raw']): void
    {
        Http::fake([
            '*/v1/health' => Http::response(['ok' => true, 'features' => $features], 200),
            '*/v1/ocr' => Http::response($ocrResponse, $status),
        ]);
    }

    public function test_boxes_are_rebuilt_from_saved_raw_data_without_touching_text(): void
    {
        $this->fakeService([
            'raw_key' => str_repeat('a', 64),
            'usage' => ['calls' => 0, 'images' => 1],
            'results' => [
                ['field_key' => 'c01.chuc_vu', 'text' => 'lãnh đạo', 'bbox_norm' => [0.6, 0.19, 0.2, 0.03],
                    'words' => [$this->word('lãnh', 0.661), $this->word('đạo', 0.724)]],
                ['field_key' => 'c04.tra_loi', 'text' => 'Xã Lục Ngạn',
                    'words' => [$this->word('Xã', 0.377), $this->word('Lục', 0.46), $this->word('Ngạn', 0.515)]],
                // Lần OCR này đọc ra chữ khác: khung không còn khớp với chữ đã lưu.
                ['field_key' => 'c05.tra_loi', 'text' => 'Vải thiều Lục Ngạn', 'words' => [$this->word('Vải', 0.3)]],
            ],
        ]);

        $this->artisan('ocr:recompute-boxes')->assertExitCode(0);

        $chucVu = $this->fields['c01.chuc_vu']->fresh();
        $this->assertSame([0.661, 0.724], array_map(fn ($w) => $w['bbox_norm'][0], $chucVu->words));
        $this->assertSame('aligned', $chucVu->words[0]['variant']);
        $this->assertSame('lãnh đạo', $chucVu->value);
        $this->assertSame('2026-12-01 08:00:00', $chucVu->updated_at->format('Y-m-d H:i:s'));

        $c04 = $this->fields['c04.tra_loi']->fresh();
        $this->assertCount(3, $c04->words);
        $this->assertSame('xã Lục Ngạn, Bắc Giang', $c04->value);

        $this->assertSame(0.559, $this->fields['c05.tra_loi']->fresh()->words[0]['bbox_norm'][0]);
        $this->assertSame([0.6, 0.19, 0.2, 0.03], $this->page->fresh()->meta['field_bboxes']['c01.chuc_vu']);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/v1/ocr')) {
                return false;
            }
            $parts = collect($request->data())->keyBy('name');
            $config = json_decode((string) $parts['model_config']['contents'], true);

            return $parts['reuse_raw']['contents'] === '1'
                && $parts['expected_text']['contents'] === 'Câu 1 ... Chức vụ: lãnh đạo'
                && ! array_key_exists('secret', $config);
        });
    }

    public function test_update_text_rewrites_only_fields_nobody_has_touched(): void
    {
        $this->fields['c01.chuc_vu']->update(['status' => 'approved']);
        $this->fakeService([
            'raw_key' => str_repeat('a', 64),
            'results' => [
                ['field_key' => 'c01.chuc_vu', 'text' => 'trưởng phòng', 'words' => [$this->word('trưởng', 0.66)]],
                ['field_key' => 'c05.tra_loi', 'text' => 'Vải thiều Lục Ngạn', 'words' => [$this->word('Vải', 0.3)]],
            ],
        ]);

        $this->artisan('ocr:recompute-boxes', ['--update-text' => true])->assertExitCode(0);

        $c05 = $this->fields['c05.tra_loi']->fresh();
        $this->assertSame('Vải thiều Lục Ngạn', $c05->value);
        $this->assertSame(0.3, $c05->words[0]['bbox_norm'][0]);
        $this->assertTrue($c05->events()->where('action', 'ocr')->where('new_value', 'Vải thiều Lục Ngạn')->exists());

        $chucVu = $this->fields['c01.chuc_vu']->fresh();
        $this->assertSame('lãnh đạo', $chucVu->value);
        $this->assertSame(0.559, $chucVu->words[0]['bbox_norm'][0]);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->fakeService([
            'raw_key' => str_repeat('a', 64),
            'results' => [['field_key' => 'c01.chuc_vu', 'text' => 'lãnh đạo', 'words' => [$this->word('lãnh', 0.661)]]],
        ]);

        $this->artisan('ocr:recompute-boxes', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame(0.559, $this->fields['c01.chuc_vu']->fresh()->words[0]['bbox_norm'][0]);
    }

    public function test_an_old_service_is_never_asked_to_ocr(): void
    {
        $this->fakeService(['results' => []], 200, []);

        $this->artisan('ocr:recompute-boxes')->assertExitCode(1);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/v1/ocr'));
    }

    public function test_it_stops_when_the_service_does_not_confirm_using_raw_data(): void
    {
        $this->fakeService(['results' => [['field_key' => 'c01.chuc_vu', 'text' => 'lãnh đạo', 'words' => [$this->word('lãnh', 0.661)]]]]);

        $this->artisan('ocr:recompute-boxes')->assertExitCode(1);

        $this->assertSame(0.559, $this->fields['c01.chuc_vu']->fresh()->words[0]['bbox_norm'][0]);
    }

    public function test_pages_without_raw_data_are_listed_and_left_alone(): void
    {
        $this->fakeService(['detail' => 'Không tìm thấy dữ liệu thô', 'raw_missing' => true], 409);

        $this->artisan('ocr:recompute-boxes')
            ->expectsOutputToContain('không còn dữ liệu thô')
            ->assertExitCode(0);

        $this->assertSame(0.559, $this->fields['c01.chuc_vu']->fresh()->words[0]['bbox_norm'][0]);
    }
}
