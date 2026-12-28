<?php

namespace Tests\Feature\Ocr;

use App\Models\Account\Role;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrBatch;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OcrPhasesIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private LabelOcrTemplate $template;
    private LabelOcrForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin','manager'] as $i => $slug) {
            $role = Role::firstOrCreate(['slug'=>$slug], ['name'=>$slug]);
            $this->{$slug} = User::create(['role_id'=>$role->id, 'name'=>$slug, 'username'=>$slug,
                'email'=>$slug.'@example.test','phone'=>'090999999'.$i,'password'=>'test','status'=>'active']);
        }
        $this->template = LabelOcrTemplate::create(['template_id'=>'b1','version'=>'1.0','kind'=>'questionnaire',
            'title'=>'Phiếu vải','pages'=>1, 'schema'=>['fields'=>[
                ['id'=>'fruit','page'=>1,'label'=>'Quả','type'=>'text_block','section'=>'I','bbox'=>[10,20,80,60]],
                ['id'=>'contact','page'=>1,'label'=>'Liên hệ','type'=>'phone','pii'=>true],
            ]]]);
        $this->form = LabelOcrForm::create(['template_id'=>'b1','template_version'=>'1.0','status'=>'approved','created_by'=>$this->admin->id]);
        $this->form->pages()->create(['page_no'=>1,'status'=>'ready','original_path'=>'blank.png']);
        foreach (['fruit'=>"Vải thiều\nngọt", 'contact'=>'PII-PRIVATE'] as $key=>$value) {
            $this->form->fields()->create(['field_key'=>$key,'value'=>$value,'ocr_text'=>$value,'page_no'=>1,'status'=>'approved']);
        }
    }

    public function test_export_includes_all_fields_snapshots_and_imports_markdown_into_a_new_form(): void
    {
        $input = ['scope'=>'single','form_ids'=>[$this->form->id],'formats'=>['md']];
        $md = $this->actingAs($this->manager)->post('/labeler/ocr/export/generate', $input)
            ->assertOk()->assertSee('ocr-field fruit')->assertSee('PII-PRIVATE')->getContent();
        $snapshot = $this->form->snapshots()->sole();
        $this->assertEquals(1, $snapshot->version);
        $this->assertCount(2, $snapshot->data['fields']);
        $this->post('/labeler/ocr/templates/'.$this->template->id.'/import-markdown', [
            'markdown'=>UploadedFile::fake()->createWithContent('phieu.md', $md),
        ])->assertRedirect();
        $imported = LabelOcrForm::latest('id')->firstOrFail();
        $this->assertNotSame($this->form->id, $imported->id);
        $this->assertSame("Vải thiều\nngọt", $imported->fields()->where('field_key','fruit')->sole()->value);
        $this->assertSame('PII-PRIVATE', $imported->fields()->where('field_key','contact')->sole()->value);
        $this->getJson("/labeler/ocr/forms/{$imported->id}/data")->assertOk()
            ->assertJsonPath('pages.0.aligned_url', route('labeler.ocr.templates.image', [$this->template,1]));
        $this->form->update(['status'=>'ready']);
        $this->postJson('/labeler/ocr/export/generate', $input)->assertUnprocessable();
        $this->assertSame(1, $this->form->snapshots()->count());
    }

    public function test_publishing_to_knowledge_is_idempotent_and_rolls_back_on_export_failure(): void
    {
        $kb = LabelKnowledgeBase::create(['name'=>'Kho','status'=>'active']);
        $input = ['scope'=>'single','form_ids'=>[$this->form->id],'formats'=>['knowledge'],'knowledge_base_id'=>$kb->id];
        $this->actingAs($this->admin);
        $this->post('/labeler/ocr/export/generate', $input)->assertRedirect();
        $this->post('/labeler/ocr/export/generate', $input)->assertRedirect();
        $doc = $kb->documents()->sole();
        $chunk = $doc->chunks()->sole();
        $this->assertSame('ocr_phieu', $doc->source_type);
        $this->assertSame('fruit', $chunk->metadata['ma_cau']);
        $this->assertStringNotContainsString('PII-PRIVATE', $doc->content);
        $this->assertStringNotContainsString('PII-PRIVATE', $chunk->toJson());
        Http::fake(['*/export/docx'=>Http::response([], 503)]);
        $input['formats'] = ['docx','knowledge'];
        $this->post('/labeler/ocr/export/generate', $input)->assertSessionHas('error');
        $this->assertSame(2, $this->form->snapshots()->count());
    }

    public function test_history_cross_review_restore_and_all_field_events(): void
    {
        config(['services.ocr.cross_review'=>true]);
        $field = $this->form->fields()->where('field_key','fruit')->firstOrFail();
        $base = '/labeler/ocr/forms/'.$this->form->id;
        $this->actingAs($this->manager)->postJson("$base/fields/$field->id", ['value'=>'Mới','status'=>'edited'])->assertOk();
        // Manager không có quyền duyệt (403), còn Admin tự sửa dưới cross_review bị 409 và Admin thứ 2 duyệt được (200)
        $this->postJson("$base/fields/$field->id", ['status'=>'approved'])->assertForbidden();
        $this->postJson("$base/pages/1/approve")->assertForbidden();
        $this->actingAs($this->admin)->postJson("$base/fields/$field->id", ['value'=>'Mới bởi Admin','status'=>'edited'])->assertOk();
        $this->actingAs($this->admin)->postJson("$base/fields/$field->id", ['status'=>'approved'])->assertConflict();
        $this->actingAs($this->admin)->postJson("$base/pages/1/approve")->assertConflict();
        $secondAdmin = User::create([
            'role_id' => $this->admin->role_id,
            'name' => 'Admin 2',
            'username' => 'admin2',
            'email' => 'admin2@example.test',
            'phone' => '0909999988',
            'password' => 'test',
            'status' => 'active',
        ]);
        $this->actingAs($secondAdmin)->postJson("$base/pages/1/approve")->assertOk();
        $event = $field->events()->firstOrFail();
        $contactEvent = $this->form->fields()->where('field_key','contact')->first()->events()->create(['action'=>'ocr','new_value'=>'PII-PRIVATE']);
        $this->actingAs($this->manager)->get("$base/history")->assertOk()->assertSee('Mới')->assertSee('PII-PRIVATE');
        $this->post("$base/restore", ['event_id'=>$contactEvent->id])->assertRedirect();
        $this->post("$base/restore", ['event_id'=>$event->id])->assertRedirect();
        $this->assertSame('restore', $field->events()->latest('id')->value('action'));
        $this->assertSame('edited', $field->fresh()->status);
        $this->assertSame("Vải thiều\nngọt", $field->fresh()->ocr_text);
    }

    public function test_layout_preserves_pinned_version_and_rejects_stale_or_invalid_changes(): void
    {
        $url = "/labeler/ocr/templates/{$this->template->id}/pages/1/boxes";
        $payload = ['boxes'=>[['id'=>'fruit','bbox'=>[5,6,70,80]]]];
        $this->actingAs($this->manager)->putJson($url, $payload)->assertForbidden();
        $this->actingAs($this->admin)->putJson($url, ['boxes'=>[['id'=>'fruit','bbox'=>[10,0,40000,7]]]])->assertUnprocessable();
        $this->putJson($url, $payload)->assertOk();
        $new = LabelOcrTemplate::latest('id')->firstOrFail();
        $this->assertNotSame($this->template->id, $new->id);
        $this->assertSame([5,6,70,80], $new->schema['fields'][0]['bbox']);
        $this->assertSame([10,20,80,60], $this->template->fresh()->schema['fields'][0]['bbox']);
        $this->assertSame('1.0', $this->form->fresh()->template_version);
        $this->putJson($url, $payload)->assertConflict();
        $this->deleteJson('/labeler/ocr/templates/'.$this->template->id)->assertConflict();
    }

    public function test_collab_token_and_internal_commits_recheck_permissions_and_revision(): void
    {
        config(['services.ocr.token'=>'ocr-test-internal','services.ocr.collab_url'=>'/labeler/ocr/ws/']);
        $field = $this->form->fields()->where('field_key','fruit')->firstOrFail();
        $secretField = $this->form->fields()->where('field_key','contact')->firstOrFail();
        $token = $this->actingAs($this->manager)->getJson('/labeler/ocr/collab-token/'.$this->form->id)->assertOk()->json('token');
        [$body,$sig] = explode('.', $token);
        $this->assertSame(hash_hmac('sha256','ocr-ws.'.$body,'ocr-test-internal'), $sig);
        $claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($claims['can_view_pii']);
        auth()->logout();
        $path = "/labeler/ocr/internal/forms/{$this->form->id}/state?user_id={$this->manager->id}&field_id=";
        $this->getJson($path.$field->id)->assertForbidden();
        $headers = ['X-OCR-Token'=>'ocr-test-internal'];
        $this->getJson($path.$secretField->id, $headers)->assertOk()->assertJsonPath('pii', false);
        $this->getJson($path.$field->id, $headers)->assertOk()->assertJsonPath('revision',0);
        $data = ['user_id'=>$this->manager->id,'form_id'=>$this->form->id,'field_id'=>$field->id,
            'revision'=>0,'update'=>base64_encode('state'),'value'=>'  Vải  ','delta'=>['ops'=>[['insert'=>'  Vải  ']]]];
        $this->postJson('/labeler/ocr/internal/field-events', $data, $headers)->assertOk();
        $this->postJson('/labeler/ocr/internal/field-events', $data, $headers)->assertConflict();
        $this->assertSame('  Vải  ', $field->fresh()->value);
        $this->assertSame($this->manager->id, $field->events()->sole()->user_id);
        $this->getJson($path.$field->id, $headers)->assertOk()->assertJsonPath('update',$data['update']);
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.1'])->getJson($path.$field->id, $headers)->assertForbidden();
    }

    public function test_mixed_upload_rejects_the_whole_batch_before_dispatch(): void
    {
        Queue::fake();
        Storage::fake('ocr');
        $this->actingAs($this->manager)->postJson('/labeler/ocr/upload', [
            'template_hint' => 'freeform',
            'files' => [
                UploadedFile::fake()->image('trang-1.png'),
                UploadedFile::fake()->createWithContent('ghi-chu.txt', 'Tệp văn bản'),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('files.1');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('label_ocr_batches', 0);
        $this->assertDatabaseCount('label_ocr_forms', 1);
        $this->assertSame([], Storage::disk('ocr')->allFiles());
    }

    public function test_session_with_an_old_revision_cannot_replace_a_restored_value(): void
    {
        config(['services.ocr.token' => 'test-service']);
        $field = $this->form->fields()->where('field_key', 'fruit')->sole();
        $original = $field->events()->create(['action' => 'ocr', 'new_value' => $field->ocr_text]);
        $headers = ['X-OCR-Token' => 'test-service'];
        $stateUrl = "/labeler/ocr/internal/forms/{$this->form->id}/state?user_id={$this->manager->id}&field_id={$field->id}";
        $edit = [
            'user_id' => $this->manager->id, 'form_id' => $this->form->id, 'field_id' => $field->id,
            'revision' => $original->id, 'update' => base64_encode('opaque-test-state'),
            'value' => 'Vải chín', 'delta' => ['ops' => [['insert' => 'Vải chín']]],
        ];
        $edit['revision'] = $this->postJson('/labeler/ocr/internal/field-events', $edit, $headers)
            ->assertOk()->json('revision');
        $this->getJson($stateUrl, $headers)->assertOk()->assertJsonPath('update', $edit['update']);

        $this->actingAs($this->admin)->post("/labeler/ocr/forms/{$this->form->id}/restore", [
            'event_id' => $original->id,
        ])->assertRedirect();
        $restore = $field->events()->where('action', 'restore')->sole();
        $this->postJson('/labeler/ocr/internal/field-events', $edit, $headers)->assertConflict();
        $this->getJson($stateUrl, $headers)->assertOk()->assertJsonPath('revision', $restore->id)
            ->assertJsonPath('epoch', $restore->id)->assertJsonPath('update', null)
            ->assertJsonPath('value', $original->new_value);
        $this->assertSame(3, $field->events()->count());
    }

    public function test_snapshot_restore_is_atomic_and_requires_review_again(): void
    {
        $url = "/labeler/ocr/forms/{$this->form->id}/restore";
        $this->actingAs($this->admin)->post('/labeler/ocr/export/generate', [
            'scope' => 'single', 'form_ids' => [$this->form->id], 'formats' => ['json'],
        ])->assertOk();
        $snapshot = $this->form->snapshots()->sole();
        $field = $this->form->fields()->where('field_key', 'fruit')->sole();
        $contactField = $this->form->fields()->where('field_key', 'contact')->sole();
        $field->update(['value' => 'Đợt sau', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        $contactField->update(['value' => '0999999999', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);

        // Manager khôi phục được cả bản chụp chứa trường liên hệ (không còn bị chặn PII)
        $this->actingAs($this->manager)->post($url, ['snapshot_id' => $snapshot->id])->assertRedirect();
        $field->refresh();
        $contactField->refresh();
        $this->assertSame("Vải thiều\nngọt", $field->value);
        $this->assertSame('PII-PRIVATE', $contactField->value);
        $this->assertSame('ready', $this->form->fresh()->status);
        $this->assertSame('edited', $field->status);
        $this->assertNull($field->reviewed_by);
        $this->assertNull($field->reviewed_at);
        $event = $field->events()->sole();
        $this->assertSame('restore', $event->action);
        $this->assertSame($this->manager->id, $event->user_id);
        $this->assertSame('Đợt sau', $event->old_value);
        $this->assertSame($field->value, $event->new_value);
    }

    public function test_batch_export_excludes_other_batches_and_unresolved_red_marks(): void
    {
        $batch = LabelOcrBatch::create(['name' => 'Đợt A']);
        $otherBatch = LabelOcrBatch::create(['name' => 'Đợt B']);
        $this->form->update(['batch_id' => $batch->id]);
        $flagged = $this->form->replicate();
        $flagged->save();
        $flagged->fields()->create(['field_key' => 'fruit', 'page_no' => 1, 'value' => 'Chưa đối chiếu', 'status' => 'approved']);
        $mark = $flagged->marks()->create(['color' => 'red']);
        $outsider = $this->form->replicate();
        $outsider->batch_id = $otherBatch->id;
        $outsider->save();
        $outsider->fields()->create(['field_key' => 'fruit', 'page_no' => 1, 'value' => 'Ngoài đợt', 'status' => 'approved']);

        $payload = ['scope' => 'batch', 'batch_id' => $batch->id, 'formats' => ['json']];
        $this->actingAs($this->manager)->postJson('/labeler/ocr/export/generate', $payload)
            ->assertOk()->assertJsonPath('id', $this->form->id)->assertJsonCount(2, 'fields')
            ->assertJsonPath('fields.0.field_key', 'fruit')
            ->assertJsonPath('fields.1.field_key', 'contact');
        $this->assertSame(0, $flagged->snapshots()->count());
        $this->assertSame(0, $outsider->snapshots()->count());

        $mark->update(['resolved_at' => now()]);
        $response = $this->post('/labeler/ocr/export/generate', $payload)->assertDownload('du-lieu-ocr.zip');
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $this->assertTrue($zip->open($path) === true);
            try {
                $this->assertSame(2, $zip->numFiles);
                foreach ([[$this->form, 2, ['fruit', 'contact']], [$flagged, 1, ['fruit']]] as [$form, $version, $expectedKeys]) {
                    $json = $zip->getFromName("phieu-{$form->id}-v{$version}.json");
                    $this->assertNotFalse($json);
                    $record = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    $this->assertSame($form->id, $record['id']);
                    $this->assertSame($expectedKeys, array_column($record['fields'], 'field_key'));
                    $this->assertSame($version, $form->snapshots()->latest('version')->firstOrFail()->version);
                }
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
        $this->assertSame(0, $outsider->snapshots()->count());
    }

    public static function rejectedMarkdown(): array
    {
        return [
            'duplicate key after valid field' => ["<!-- ocr-field fruit -->\n> Lần hai", 422],
            'unknown key after valid field' => ["<!-- ocr-field unknown -->\n> Mới", 422],
            'different template version' => ['<!-- ocr-template b1 2.0 -->', 422],
        ];
    }

    #[DataProvider('rejectedMarkdown')]
    public function test_rejected_markdown_does_not_leave_a_partial_form(string $suffix, int $status): void
    {
        $file = UploadedFile::fake()->createWithContent('nhap.md', "<!-- ocr-field fruit -->\n> Vải chín\n\n".$suffix."\n");
        $this->actingAs($this->manager)->postJson("/labeler/ocr/templates/{$this->template->id}/import-markdown", [
            'markdown' => $file,
        ])->assertStatus($status);

        $this->assertDatabaseCount('label_ocr_forms', 1);
        $this->assertDatabaseCount('label_ocr_pages', 1);
        $this->assertDatabaseCount('label_ocr_fields', 2);
        $this->assertDatabaseCount('label_ocr_field_events', 0);
    }

    public function test_stale_reference_upload_keeps_only_the_published_image(): void
    {
        $disk = Storage::fake('ocr');
        $url = "/labeler/ocr/templates/{$this->template->id}/pages/1/reference";
        $first = UploadedFile::fake()->image('anh-trang.png', 200, 300);
        $bytes = $first->get();
        $this->actingAs($this->admin)->post($url, ['image' => $first])->assertRedirect();
        $version = LabelOcrTemplate::latest('id')->firstOrFail();
        $path = $version->schema['reference_images'][1];
        $this->assertArrayNotHasKey('reference_images', $this->template->fresh()->schema);

        $this->postJson($url, ['image' => UploadedFile::fake()->image('anh-cu.png', 80, 90)])->assertConflict();
        $this->assertSame([$path], $disk->allFiles('references'));
        $this->assertDatabaseCount('label_ocr_templates', 2);
        $response = $this->get("/labeler/ocr/templates/{$version->id}/pages/1/image")
            ->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($bytes, $response->getContent());
    }

    public function test_export_index_reports_accurate_blocked_total_red_mark_guidance_and_avoids_template_n_plus_one(): void
    {
        $redForm = LabelOcrForm::create([
            'template_id' => 'b1', 'template_version' => '1.0', 'code' => 'B1-RED',
            'status' => 'approved', 'created_by' => $this->admin->id,
        ]);
        $redForm->fields()->create([
            'field_key' => 'fruit', 'value' => 'Vải', 'page_no' => 1, 'status' => 'approved',
        ]);
        $redForm->marks()->create(['color' => 'red']);

        for ($i = 1; $i <= 22; $i++) {
            $pending = LabelOcrForm::create([
                'template_id' => 'b1', 'template_version' => '1.0', 'code' => sprintf('B1-P%02d', $i),
                'status' => 'ready', 'created_by' => $this->admin->id,
            ]);
            $pending->fields()->create([
                'field_key' => 'fruit', 'value' => 'Chưa duyệt', 'page_no' => 1, 'status' => 'edited',
            ]);
        }

        // Phiếu danh sách ký nhận hiển thị bình thường với manager
        LabelOcrTemplate::create([
            'template_id' => 'roster', 'version' => '1.0', 'kind' => 'roster',
            'title' => 'Danh sách ký nhận', 'pages' => 1, 'schema' => ['fields' => []],
        ]);
        $rosterForm = LabelOcrForm::create([
            'template_id' => 'roster', 'template_version' => '1.0', 'code' => 'ROSTER-LIST',
            'status' => 'ready', 'created_by' => $this->admin->id,
        ]);
        $rosterForm->fields()->create([
            'field_key' => 'row_01.ho_ten', 'value' => 'Nguyễn Văn Danh Sách', 'page_no' => 1, 'status' => 'edited',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($this->manager)->get('/labeler/ocr/export');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $templateQueries = array_filter(
            $queries,
            fn (array $q) => str_contains((string) ($q['query'] ?? ''), 'label_ocr_templates')
        );
        // 1 preload query in OcrExportController (O(1), no N+1).
        $this->assertLessThanOrEqual(1, count($templateQueries), 'Expected constant O(1) queries for label_ocr_templates across 20 blocked forms.');

        $response->assertOk()
            ->assertViewHas('blockedFormsTotal', 24)
            ->assertViewHas('blockedForms', fn ($items) => $items->count() === 20)
            ->assertViewHas('formChoices', fn ($choices) => $choices->pluck('id')->contains($redForm->id))
            ->assertSee('24 phiếu bị chặn khi xuất mặc định')
            ->assertSee('Đang hiển thị 20/24 phiếu đầu tiên.')
            ->assertSee('B1-RED')
            ->assertSee('còn 1 dấu đỏ chưa xử lý (đã có trong danh sách chọn nếu bỏ chọn “Chỉ lấy phiếu không còn dấu đỏ”)')
            ->assertSee('PII-PRIVATE');
    }

    public function test_manager_can_only_save_and_reopen_approved_fields_while_admin_can_edit_and_approve(): void
    {
        config(['services.ocr.cross_review' => false]);
        $field = $this->form->fields()->where('field_key', 'fruit')->firstOrFail();
        $field->update(['reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        $base = '/labeler/ocr/forms/' . $this->form->id;

        // 1. Giao diện & JSON payload: manager chỉ thấy nút Lưu (không thấy Duyệt), admin thấy cả hai
        $this->actingAs($this->manager)->get($base)
            ->assertOk()
            ->assertSee('id="ocr-btn-save-page"', false)
            ->assertDontSee('id="ocr-btn-approve-page"', false)
            ->assertSee('data-can-approve="0"', false);

        $this->actingAs($this->manager)->getJson("$base/data")
            ->assertOk()
            ->assertJsonPath('permissions.can_approve', false);

        $this->actingAs($this->admin)->get($base)
            ->assertOk()
            ->assertSee('id="ocr-btn-save-page"', false)
            ->assertSee('id="ocr-btn-approve-page"', false)
            ->assertSee('data-can-approve="1"', false);

        $this->actingAs($this->admin)->getJson("$base/data")
            ->assertOk()
            ->assertJsonPath('permissions.can_approve', true);

        // 2. Manager sửa lại ô đã duyệt -> lưu thành công và tự chuyển về edited (chờ duyệt lại) + xóa reviewer + phiếu về ready
        $this->actingAs($this->manager)
            ->postJson("$base/fields/{$field->id}", ['value' => 'Vải thiều Lục Ngạn'])
            ->assertOk()
            ->assertJsonPath('field.status', 'edited')
            ->assertJsonPath('field.reviewer', null)
            ->assertJsonPath('form_status', 'ready');

        $fresh = $field->fresh();
        $this->assertSame('Vải thiều Lục Ngạn', $fresh->value);
        $this->assertSame('edited', $fresh->status);
        $this->assertNull($fresh->reviewed_by);
        $this->assertNull($fresh->reviewed_at);
        $this->assertSame('ready', $this->form->fresh()->status);

        // 3. Manager cố gọi API duyệt ô hoặc duyệt trang -> 403 Forbidden
        $this->actingAs($this->manager)
            ->postJson("$base/fields/{$field->id}", ['status' => 'approved'])
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->postJson("$base/pages/1/approve")
            ->assertForbidden();

        // 4. Admin (người có thẩm quyền) được phép vừa sửa vừa duyệt trực tiếp
        $this->actingAs($this->admin)
            ->postJson("$base/fields/{$field->id}", ['value' => 'Vải thiều chính vụ', 'status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('field.status', 'approved')
            ->assertJsonPath('field.reviewer.id', $this->admin->id)
            ->assertJsonPath('form_status', 'approved');

        $this->assertSame('approved', $field->fresh()->status);
        $this->assertSame($this->admin->id, $field->fresh()->reviewed_by);
        $this->assertSame('approved', $this->form->fresh()->status);
    }

    public function test_manager_can_flag_red_mark_and_comment_but_only_admin_can_resolve_or_delete_red_marks(): void
    {
        $field = $this->form->fields()->where('field_key', 'fruit')->firstOrFail();

        // 1. Manager gắn dấu đỏ báo nghi vấn -> phiếu chuyển sang needs_review
        $redRes = $this->actingAs($this->manager)
            ->postJson('/labeler/ocr/marks', [
                'form_id' => $this->form->id,
                'field_id' => $field->id,
                'color' => 'red',
                'comment' => 'Chữ mờ, nhờ chuyên gia xem lại',
            ])
            ->assertCreated()
            ->assertJsonPath('form_status', 'needs_review');
        $redMarkId = $redRes->json('mark.id');

        // 2. Manager vẫn được bình luận thêm nhưng bị chặn 403 khi tự đóng (Xong) hoặc xóa dấu đỏ
        $this->actingAs($this->manager)
            ->postJson("/labeler/ocr/marks/{$redMarkId}/comments", ['body' => 'Bổ sung thêm bối cảnh'])
            ->assertCreated();
        $this->actingAs($this->manager)
            ->patchJson("/labeler/ocr/marks/{$redMarkId}/resolve")
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->deleteJson("/labeler/ocr/marks/{$redMarkId}")
            ->assertForbidden();

        // 3. Dấu màu không phải đỏ (cam) manager vẫn tự đóng & xóa bình thường
        $orangeId = $this->actingAs($this->manager)
            ->postJson('/labeler/ocr/marks', [
                'form_id' => $this->form->id,
                'field_id' => $field->id,
                'color' => 'orange',
                'comment' => 'Ghi chú nhẹ',
            ])
            ->assertCreated()
            ->json('mark.id');
        $this->actingAs($this->manager)->patchJson("/labeler/ocr/marks/{$orangeId}/resolve")->assertOk();
        $this->actingAs($this->manager)->deleteJson("/labeler/ocr/marks/{$orangeId}")->assertOk();

        // 4. Admin đóng dấu đỏ -> phiếu quay lại trạng thái approved và admin cũng xóa được dấu đỏ
        $this->actingAs($this->admin)
            ->patchJson("/labeler/ocr/marks/{$redMarkId}/resolve")
            ->assertOk()
            ->assertJsonPath('form_status', 'approved');
        $this->actingAs($this->admin)
            ->deleteJson("/labeler/ocr/marks/{$redMarkId}")
            ->assertOk();
    }

    public function test_save_field_preserves_spaces_in_value_delta_and_heals_corrupted_delta(): void
    {
        $field = $this->form->fields()->where('field_key', 'fruit')->firstOrFail();
        $base = "/labeler/ocr/forms/{$this->form->id}";

        $delta = [
            'ops' => [
                ['insert' => 'Thôn', 'attributes' => ['ocrword' => '0']],
                ['insert' => ' '],
                ['insert' => 'Duất ', 'attributes' => ['ocrword' => '1']],
                ['insert' => 'Du,', 'attributes' => ['ocrword' => '2']],
                ['insert' => ' xã', 'attributes' => ['ocrword' => '3']],
                ['insert' => ' '],
                ['insert' => 'Phúc', 'attributes' => ['ocrword' => '4']],
                ['insert' => ' '],
                ['insert' => "Hòa\n", 'attributes' => ['ocrword' => '5']],
            ],
        ];

        // 1. Lưu Quill Delta có op khoảng trắng đứng riêng + khoảng trắng đầu/cuối + \n không bị TrimStrings/ConvertEmptyStringsToNull cắt mất
        $saveRes = $this->actingAs($this->manager)
            ->postJson("$base/fields/{$field->id}", [
                'value' => 'Thôn Duất Du, xã Phúc Hòa',
                'value_delta' => $delta,
                'status' => 'edited',
            ])
            ->assertOk()
            ->assertJsonPath('field.value', 'Thôn Duất Du, xã Phúc Hòa')
            ->assertJsonPath('field.value_delta.ops.0.attributes.ocrword', '0')
            ->assertJsonPath('field.value_delta.ops.1.insert', ' ')
            ->assertJsonPath('field.value_delta.ops.2.insert', 'Duất ')
            ->assertJsonPath('field.value_delta.ops.4.insert', ' xã')
            ->assertJsonPath('field.value_delta.ops.8.insert', "Hòa\n");

        $this->assertSame($delta, $field->fresh()->value_delta);
        $this->assertSame($delta, $saveRes->json('field.value_delta'));

        // 2. Tải lại /data trả về nguyên vẹn value_delta có đủ dấu cách
        $dataFields = collect($this->actingAs($this->manager)->getJson("$base/data")->assertOk()->json('fields'));
        $loaded = $dataFields->firstWhere('id', $field->id);
        $this->assertSame($delta, $loaded['value_delta']);

        // 3. Tự phục hồi bản ghi cũ từng bị TrimStrings/ConvertEmptyStringsToNull làm rụng dấu cách thành null
        $field->forceFill([
            'value' => 'Thôn Duất Du, xã Phúc Hòa',
            'value_delta' => [
                'ops' => [
                    ['insert' => 'Thôn', 'attributes' => ['ocrword' => '0']],
                    ['insert' => null],
                    ['insert' => 'Duất', 'attributes' => ['ocrword' => '1']],
                ],
            ],
        ])->save();

        $healedFields = collect($this->actingAs($this->manager)->getJson("$base/data")->assertOk()->json('fields'));
        $healed = $healedFields->firstWhere('id', $field->id);
        $this->assertSame('Thôn Duất Du, xã Phúc Hòa', $healed['value']);
        $this->assertNull($healed['value_delta']);

        // 4. Xóa trắng ô nhập lưu về chuỗi rỗng '' chứ không thành null (tránh hồi sinh ocr_text cũ khi tải lại)
        $this->actingAs($this->manager)
            ->postJson("$base/fields/{$field->id}", [
                'value' => '',
                'value_delta' => ['ops' => [['insert' => "\n"]]],
                'status' => 'edited',
            ])
            ->assertOk()
            ->assertJsonPath('field.value', '');
        $this->assertSame('', $field->fresh()->value);
    }

    public function test_export_marks_red_forms_in_ui_and_redirects_html_submit_with_friendly_error(): void
    {
        $field = $this->form->fields()->where('field_key', 'fruit')->firstOrFail();
        $this->form->marks()->create([
            'field_id' => $field->id,
            'color' => 'red',
            'created_by' => $this->manager->id,
        ]);
        $this->form->update(['status' => 'needs_review']);

        // 1. Trang xuất đánh dấu rõ phiếu còn dấu đỏ trong dropdown để JS khóa nút Xuất khi đang bật lọc dấu đỏ
        $this->actingAs($this->admin)
            ->get('/labeler/ocr/export?form=' . $this->form->id)
            ->assertOk()
            ->assertSee('data-open-red="1"', false)
            ->assertSee('(còn 1 dấu đỏ)')
            ->assertSee('id="ocr-without-red-check"', false)
            ->assertSee('id="ocr-export-block-hint"', false);

        // 2. Submit HTML form khi vẫn bật without_red=1 -> redirect về trang kèm flash error dễ hiểu (không bung trang lỗi Symfony 422)
        $payload = [
            'scope' => 'single',
            'form_ids' => [$this->form->id],
            'formats' => ['json'],
            'without_red' => '1',
        ];
        $this->actingAs($this->admin)
            ->from('/labeler/ocr/export?form=' . $this->form->id)
            ->post('/labeler/ocr/export/generate', $payload)
            ->assertRedirect('/labeler/ocr/export?form=' . $this->form->id)
            ->assertSessionHas('error', fn ($msg) => str_contains((string) $msg, 'còn dấu đỏ chưa xử lý'));

        // 3. Request JSON vẫn giữ HTTP 422 cho API caller
        $this->actingAs($this->admin)
            ->postJson('/labeler/ocr/export/generate', $payload)
            ->assertUnprocessable();

        // 4. Bỏ lọc dấu đỏ (without_red=0) -> xuất thành công bình thường
        $this->actingAs($this->admin)
            ->post('/labeler/ocr/export/generate', array_merge($payload, ['without_red' => '0']))
            ->assertOk();
    }

    public function test_word_draft_exports_unapproved_forms_with_review_states_and_writes_nothing(): void
    {
        $fruit = $this->form->fields()->where('field_key', 'fruit')->firstOrFail();
        $contact = $this->form->fields()->where('field_key', 'contact')->firstOrFail();
        $contact->update(['status' => 'edited']);
        $this->form->fields()->create(['field_key' => 'extra', 'value' => null, 'page_no' => 1, 'status' => 'approved']);
        $red = $this->form->marks()->create(['field_id' => $fruit->id, 'color' => 'red', 'created_by' => $this->manager->id]);
        $red->comments()->create(['user_id' => $this->manager->id, 'body' => 'Đọc là "vải thiều" hay "vải tu hú"?']);
        $red->comments()->create(['user_id' => $this->admin->id, 'body' => 'Để hỏi lại bác Nam']);
        $this->form->marks()->create(['field_id' => $contact->id, 'color' => 'orange', 'created_by' => $this->manager->id]);
        $this->form->marks()->create(['field_id' => $contact->id, 'color' => 'red', 'created_by' => $this->manager->id, 'resolved_at' => now()]);
        $this->form->marks()->create(['color' => 'red', 'created_by' => $this->admin->id]);
        $this->form->update(['status' => 'needs_review']);

        $sent = [];
        Http::fake(['*/export/docx-draft' => function ($request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response('DOCX');
        }]);
        $payload = ['scope' => 'single', 'form_ids' => [$this->form->id], 'formats' => ['docx'], 'draft' => '1'];
        $this->actingAs($this->manager)->post('/labeler/ocr/export/generate', $payload)
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="phieu-' . $this->form->id . '-nhap.docx"');

        $form = $sent[0]['forms'][0];
        $fields = collect($form['fields'])->keyBy('field_key');
        $this->assertSame('expert', $fields['fruit']['review']); // đã duyệt nhưng còn thắc mắc vẫn bôi vàng
        $this->assertSame('question', $fields['contact']['review']);
        $this->assertNull($fields['extra']['review']);
        $this->assertSame([], $fields['contact']['notes']); // dấu cam không ghi chú: chỉ bôi màu
        $this->assertCount(1, $fields['fruit']['notes']);
        $this->assertSame('manager', $fields['fruit']['notes'][0]['author']);
        $this->assertStringContainsString('vải tu hú', $fields['fruit']['notes'][0]['text']);
        $this->assertStringContainsString('admin (', $fields['fruit']['notes'][0]['text']);
        $this->assertCount(1, $form['notes']);
        $this->assertStringContainsString('Chưa ghi nội dung thắc mắc', $form['notes'][0]['text']);

        $this->assertSame(0, $this->form->snapshots()->count());
        $this->assertSame('needs_review', $this->form->fresh()->status);
        $this->assertSame('edited', $contact->fresh()->status);

        // Xuất chính thức vẫn chặn đúng phiếu này.
        $this->postJson('/labeler/ocr/export/generate', array_merge($payload, ['draft' => '0', 'without_red' => '0']))
            ->assertUnprocessable();
    }

    public function test_word_draft_rejects_other_formats_and_forms_without_finished_ocr(): void
    {
        Http::fake(['*/export/docx-draft' => Http::response('DOCX'), '*' => Http::response([], 500)]);
        $kb = LabelKnowledgeBase::create(['name' => 'Kho', 'status' => 'active']);
        $payload = ['scope' => 'single', 'form_ids' => [$this->form->id], 'formats' => ['docx'], 'draft' => '1', 'knowledge_base_id' => $kb->id];
        $this->actingAs($this->admin);
        foreach ([['knowledge'], ['docx', 'knowledge'], ['docx', 'json'], ['xlsx'], ['knowledge_files'], ['training'], ['md']] as $formats) {
            $this->postJson('/labeler/ocr/export/generate', array_merge($payload, ['formats' => $formats]))->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->assertSame(0, $kb->documents()->count());
        $this->assertSame(0, $this->form->snapshots()->count());

        $batch = LabelOcrBatch::create(['name' => 'Đợt nháp']);
        $this->form->update(['batch_id' => $batch->id, 'status' => 'ready']);
        $processing = $this->form->replicate();
        $processing->status = 'processing';
        $processing->save();
        $processing->fields()->create(['field_key' => 'fruit', 'page_no' => 1, 'value' => 'Đang chạy', 'status' => 'pending']);
        $this->postJson('/labeler/ocr/export/generate', array_merge($payload, ['form_ids' => [$processing->id]]))->assertUnprocessable();

        // Cả đợt: chỉ lấy phiếu đã OCR xong.
        $this->post('/labeler/ocr/export/generate', ['scope' => 'batch', 'batch_id' => $batch->id, 'formats' => ['docx'], 'draft' => '1'])
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="phieu-' . $this->form->id . '-nhap.docx"');

        $this->get('/labeler/ocr/export?form=' . $this->form->id)
            ->assertOk()
            ->assertSee('Bản nháp Word (gồm phần chưa duyệt)')
            ->assertViewHas('formChoices', fn ($c) => ! $c->pluck('id')->contains($this->form->id))
            ->assertViewHas('draftChoices', fn ($c) => $c->pluck('id')->all() === [$this->form->id])
            ->assertViewHas('draftBatches', fn ($b) => $b->sole()->draft_count === 1);
    }

    public function test_word_draft_reports_an_ocr_service_that_does_not_support_it(): void
    {
        Http::fake(['*/export/docx-draft' => Http::response(['detail' => 'Not found'], 404)]);
        $this->actingAs($this->admin)->post('/labeler/ocr/export/generate', [
            'scope' => 'single', 'form_ids' => [$this->form->id], 'formats' => ['docx'], 'draft' => '1',
        ])->assertRedirect()->assertSessionHas('error', fn ($msg) => str_contains((string) $msg, '/v1/export/docx-draft'));
    }
}
