<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OcrHistoryController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $status
    ) {}

    private function visibleFields(Request $request, LabelOcrForm $form)
    {
        abort_unless($this->permissions->canAccessForm($request->user(), $form), 403);
        $template = $this->status->getTemplateForForm($form);
        $pii = $this->permissions->canViewPii($request->user());

        return $form->fields()->orderBy('page_no')->orderBy('id')->get()
            ->filter(fn ($field) => $pii || ! $this->status->isFieldPii($template, $field->field_key, $form->template_id))
            ->keyBy('id');
    }

    public function index(Request $request, LabelOcrForm $form)
    {
        $fields = $this->visibleFields($request, $form);
        $events = LabelOcrFieldEvent::whereIn('field_id', $fields->keys())->with('user:id,name')
            ->when($request->integer('field'), fn ($q, $id) => $q->where('field_id', $id))
            ->when($request->integer('user'), fn ($q, $id) => $q->where('user_id', $id))
            ->latest('id')->paginate(40)->withQueryString();
        $authors = LabelOcrFieldEvent::whereIn('field_id', $fields->keys())->select('user_id')->distinct()
            ->with('user:id,name')->get()->pluck('user')->filter();
        $snapshots = $form->snapshots()->latest('version')->paginate(15, ['id','version','created_at'], 'versions')->withQueryString();

        return view('labeling.ocr.history', compact('form', 'fields', 'events', 'authors', 'snapshots'));
    }

    public function restore(Request $request, LabelOcrForm $form)
    {
        $data = $request->validate([
            'event_id' => 'required_without:snapshot_id|prohibits:snapshot_id|integer',
            'snapshot_id' => 'required_without:event_id|integer',
        ]);

        DB::transaction(function () use ($request, $form, $data) {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $visible = $this->visibleFields($request, $form);
            if (isset($data['event_id'])) {
                $event = LabelOcrFieldEvent::whereIn('field_id', $visible->keys())->findOrFail($data['event_id']);
                $values = [['id' => $event->field_id, 'value' => $event->new_value]];
            } else {
                $snapshot = $form->snapshots()->findOrFail($data['snapshot_id']);
                $values = $snapshot->data['fields'] ?? [];
                abort_if(empty($values), 422, 'Bản chụp chưa có dữ liệu trường.');
            }
            foreach ($values as $item) {
                abort_unless($visible->has($item['id']), 403);
                $field = $form->fields()->lockForUpdate()->findOrFail($item['id']);
                $old = $field->value;
                $field->update(['value' => $item['value'], 'value_delta' => $item['value_delta'] ?? null,
                    'status' => 'edited', 'reviewed_by' => null, 'reviewed_at' => null]);
                $field->events()->create(['action' => 'restore', 'old_value' => $old, 'new_value' => $field->value,
                    'user_id' => $request->user()->id, 'meta' => $data]);
            }
            $this->status->refreshFormStatus($form);
        });

        return redirect()->route('labeler.ocr.forms.history', $form)->with('success', 'Đã khôi phục nội dung và ghi vào lịch sử.');
    }
}
