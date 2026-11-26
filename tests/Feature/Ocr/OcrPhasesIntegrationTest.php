<?php

namespace Tests\Feature\Ocr;

use App\Models\Account\Role;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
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

    public function test_export_filters_pii_snapshots_and_imports_markdown_into_a_new_form(): void
    {
        $input = ['scope'=>'single','form_ids'=>[$this->form->id],'formats'=>['md']];
        $md = $this->actingAs($this->manager)->post('/labeler/ocr/export/generate', $input)
            ->assertOk()->assertSee('ocr-field fruit')->assertDontSee('PII-PRIVATE')->getContent();
        $snapshot = $this->form->snapshots()->sole();
        $this->assertEquals(1, $snapshot->version);
        $this->assertCount(1, $snapshot->data['fields']);
        $this->post('/labeler/ocr/templates/'.$this->template->id.'/import-markdown', [
            'markdown'=>UploadedFile::fake()->createWithContent('phieu.md', $md),
        ])->assertRedirect();
        $imported = LabelOcrForm::latest('id')->firstOrFail();
        $this->assertNotSame($this->form->id, $imported->id);
        $this->assertSame("Vải thiều\nngọt", $imported->fields()->where('field_key','fruit')->sole()->value);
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

    public function test_history_cross_review_restore_and_private_events(): void
    {
        config(['services.ocr.cross_review'=>true]);
        $field = $this->form->fields()->where('field_key','fruit')->firstOrFail();
        $base = '/labeler/ocr/forms/'.$this->form->id;
        $this->actingAs($this->manager)->postJson("$base/fields/$field->id", ['value'=>'Mới','status'=>'edited'])->assertOk();
        $this->postJson("$base/fields/$field->id", ['status'=>'approved'])->assertConflict();
        $this->postJson("$base/pages/1/approve")->assertConflict();
        $this->actingAs($this->admin)->postJson("$base/pages/1/approve")->assertOk();
        $event = $field->events()->firstOrFail();
        $private = $this->form->fields()->where('field_key','contact')->first()->events()->create(['action'=>'ocr','new_value'=>'PII-PRIVATE']);
        $this->actingAs($this->manager)->get("$base/history")->assertOk()->assertSee('Mới')->assertDontSee('PII-PRIVATE');
        $this->postJson("$base/restore", ['event_id'=>$private->id])->assertNotFound();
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
        auth()->logout();
        $path = "/labeler/ocr/internal/forms/{$this->form->id}/state?user_id={$this->manager->id}&field_id=";
        $this->getJson($path.$field->id)->assertForbidden();
        $headers = ['X-OCR-Token'=>'ocr-test-internal'];
        $this->getJson($path.$secretField->id, $headers)->assertForbidden();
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
}
