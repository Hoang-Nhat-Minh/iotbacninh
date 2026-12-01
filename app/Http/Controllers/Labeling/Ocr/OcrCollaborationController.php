<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\User;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OcrCollaborationController extends Controller
{
    public function __construct(private readonly OcrPermissionService $permissions, private readonly OcrFormStatusService $status) {}

    public function token(Request $request, LabelOcrForm $form)
    {
        abort_unless($this->permissions->canAccessForm($request->user(), $form), 403);
        $secret = (string) config('services.ocr.token');
        abort_if($secret === '' || ! config('services.ocr.collab_url'), 503);
        $claims = ['user_id'=>$request->user()->id, 'name'=>$request->user()->name, 'form_id'=>$form->id,
            'can_view_pii'=>$this->permissions->canViewPii($request->user()), 'exp'=>time()+600];
        $body = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return response()->json(['token'=>$body.'.'.hash_hmac('sha256', 'ocr-ws.'.$body, $secret)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request, LabelOcrForm $form): User
    {
        // REMOTE_ADDR is the actual peer, independent of forwarded headers.
        $secret = (string) config('services.ocr.token');
        abort_unless(in_array($request->server('REMOTE_ADDR'), ['127.0.0.1','::1'], true)
            && $secret !== '' && hash_equals($secret, (string) $request->header('X-OCR-Token')), 403);
        $user = User::findOrFail($request->integer('user_id'));
        abort_unless(! $user->isLocked() && ($user->isAdmin() || $user->isManager()) && $this->permissions->canAccessForm($user, $form), 403);
        return $user;
    }

    private function fieldState(LabelOcrForm $form, LabelOcrField $field): array
    {
        $last = $field->events()->where('action', '!=', 'review')->latest('id')->first(['id', 'meta']);
        $rev = (int) $last?->id;
        $epoch = (int) ($last?->meta['collab_epoch'] ?? $rev);
        $saved = $form->ydocUpdates()->where('seq', $field->id)->value('update');
        $record = $saved ? json_decode($saved, true) : null;
        return ['revision'=>$rev, 'epoch'=>$epoch, 'value'=>$field->value ?? $field->ocr_text ?? '',
            'delta'=>$field->value_delta, 'words'=>$field->words ?? [],
            'update'=>($record['revision'] ?? -1) === $rev ? $record['update'] : null];
    }

    public function state(Request $request, LabelOcrForm $form)
    {
        $user = $this->actor($request, $form);
        if (! $request->integer('field_id')) {
            return response()->json(['ok'=>true]);
        }
        $field = $form->fields()->findOrFail($request->integer('field_id'));
        $pii = $this->status->isFieldPii($this->status->getTemplateForForm($form), $field->field_key, $form->template_id);
        abort_if($pii && ! $this->permissions->canViewPii($user), 403);
        return response()->json($this->fieldState($form, $field) + ['pii'=>$pii]);
    }

    public function commit(Request $request)
    {
        $form = LabelOcrForm::findOrFail($request->integer('form_id'));
        $user = $this->actor($request, $form);
        $raw = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $data = \Illuminate\Support\Facades\Validator::make($raw, ['field_id'=>'required|integer','revision'=>'required|integer|min:0',
            'update'=>'required|string|max:1000000', 'value'=>'nullable|string|max:65000',
            'delta.ops'=>'present|array|max:10000', 'delta.ops.*.insert'=>'present|string'])->validate();
        return DB::transaction(function () use ($form, $data, $user, $raw) {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $field = $form->fields()->lockForUpdate()->findOrFail($data['field_id']);
            abort_if($this->status->isFieldPii($this->status->getTemplateForForm($form), $field->field_key, $form->template_id)
                && ! $this->permissions->canViewPii($user), 403);
            $state = $this->fieldState($form, $field);
            abort_unless($state['revision'] === (int) $data['revision'], 409);
            $old = $field->value;
            $field->update(['value'=>$data['value'] ?? '', 'value_delta'=>$raw['delta'], 'status'=>'edited',
                'reviewed_by'=>null, 'reviewed_at'=>null]);
            $event = $field->events()->create(['action'=>'edit','user_id'=>$user->id,'old_value'=>$old,
                'new_value'=>$field->value,'meta'=>['collab_epoch'=>$state['epoch']]]);
            $form->ydocUpdates()->updateOrCreate(['seq'=>$field->id],
                ['update'=>json_encode(['revision'=>$event->id, 'update'=>$data['update']], JSON_THROW_ON_ERROR)]);
            $this->status->refreshFormStatus($form);
            return response()->json(['revision'=>$event->id]);
        });
    }
}
