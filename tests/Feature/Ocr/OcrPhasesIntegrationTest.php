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
