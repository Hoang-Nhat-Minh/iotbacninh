<?php

namespace App\Services\Ocr;

use App\Http\Controllers\Labeling\Ocr\OcrPageImageController;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use ZipArchive;

class OcrExportService
{
    public function __construct(
        private readonly OcrFormStatusService $status,
        private readonly OcrServiceClient $client,
        private readonly OcrPageImageController $images
    ) {}

    /**
     * @param  bool  $draft  Bản nháp Word: nhận cả trường chưa duyệt, kèm `review`/`notes` để bôi màu và tạo comment.
     */
    public function capture(LabelOcrForm $form, bool $includePii, bool $withMarks, bool $draft = false): array
    {
        $openMarks = $draft ? $this->openQuestions($form) : collect();
        $tpl = $this->status->getTemplateForForm($form);
        $pages = $form->pages()->get()->keyBy('page_no');
        $fields = [];
        foreach ($form->fields()->with('events')->orderBy('page_no')->orderBy('id')->get() as $f) {
            abort_unless($draft || $f->status === 'approved', 422, 'Phiếu còn trường chưa duyệt.');
            $pii = $this->status->isFieldPii($tpl, $f->field_key, $form->template_id);
            if ($pii && ! $includePii) {
                continue;
            }
            $def = $this->status->resolveFieldView($tpl, $f->field_key);
            $meta = $pages->get($f->page_no)?->meta ?? [];
            $box = $meta['field_bboxes'][$f->field_key] ?? null;
            if ($box === null && empty($meta['is_real_scan']) && ($meta['bbox_source'] ?? '') !== 'scan' && isset($def['bbox'])) {
                [$w, $h] = $tpl->schema['page_size_px'] ?? [1654, 2339];
                [$x, $y, $bw, $bh] = $def['bbox'];
                $box = [$x / max(1, $w), $y / max(1, $h), $bw / max(1, $w), $bh / max(1, $h)];
            }
            $rowLabel = $columnIndex = null;
            if (isset($def['table_id'])) {
                $suffix = explode('.', substr($f->field_key, strlen($def['table_id']) + 1));
                $rowLabel = collect($def['rows'] ?? [])->firstWhere('value', $suffix[0])['label'] ?? null;
                if (isset($suffix[1])) {
                    $index = collect($def['columns'] ?? [])->pluck('value')->search($suffix[1], true);
                    $columnIndex = $index === false ? null : $index;
                }
            }
            $questions = $openMarks->where('field_id', $f->id);
            $fields[] = $f->only(['id', 'field_key', 'value', 'value_delta', 'page_no', 'ocr_text', 'ocr_conf', 'words', 'reviewed_by', 'reviewed_at']) + [
                'label' => $def['label'] ?? $f->field_key, 'question' => $def['question'] ?? null,
                'section' => $def['section'] ?? null, 'type' => $def['type'] ?? 'text_line',
                'options' => $def['options'] ?? [], 'bbox_norm' => $box, 'row_label' => $rowLabel, 'column_index' => $columnIndex,
                'knowledge' => $def !== null && ! $pii && in_array($form->template_id, ['b1','b2','b3','b4'], true)
                    && $tpl?->kind === 'questionnaire' && ! in_array($def['section'] ?? null, ['A'], true),
                'history' => $f->events->map->only(['id','action','user_id','old_value','new_value','created_at'])->values()->all(),
            ] + ($draft ? [
                'review' => $questions->isNotEmpty() ? $questions->first()['review'] : ($f->status === 'approved' ? null : 'pending'),
                'notes' => $questions->whereNotNull('text')->values()->all(),
            ] : []);
        }
        abort_if(empty($fields), 422, $draft ? 'Phiếu chưa có trường nào để xuất.' : 'Phiếu chưa có trường đã duyệt trong phạm vi được xuất.');
        $ids = array_column($fields, 'id');
        $marks = $withMarks ? $form->marks()->with('comments')->get()
            ->filter(fn ($m) => in_array($m->field_id, $ids, true) || ($includePii && $m->field_id === null))
            ->values()->toArray() : [];

        return $form->only(['id','code','template_id','template_version']) + [
            'kind' => $tpl?->kind, 'title' => $tpl?->title ?? $form->template_id, 'audience' => $tpl?->audience,
            'location' => $form->location, 'sections' => collect($tpl?->schema['sections'] ?? [])->pluck('title','id')->all(),
            'fields' => $fields, 'marks' => $marks, 'has_scan' => ($form->meta['source'] ?? '') !== 'markdown',
        ] + ($draft
            ? ['draft' => true, 'notes' => $openMarks->whereNull('field_id')->whereNotNull('text')->values()->all()]
            : ['version' => 1 + (int) $form->snapshots()->max('version')]);
    }

    /**
     * Dấu còn mở cần người khác trả lời, dấu đỏ xếp trước để quyết định màu của trường.
     * `text` là nội dung comment Word; dấu cam không có ghi chú thì chỉ bôi màu (`text` = null).
     */
    private function openQuestions(LabelOcrForm $form): Collection
    {
        return $form->marks()->whereIn('color', ['red', 'orange'])->whereNull('resolved_at')
            ->with(['creator:id,name', 'comments' => fn ($q) => $q->orderBy('id'), 'comments.user:id,name'])
            ->orderBy('id')->get()
            ->sortBy(fn ($m) => $m->color === 'red' ? 0 : 1)
            ->map(function ($m) {
                $red = $m->color === 'red';
                $lines = $m->comments->map(fn ($c) => ($c->user?->name ?? 'Không rõ').' ('.$c->created_at?->format('H:i d/m/Y').'): '.$c->body);
                if ($red && $lines->isEmpty()) {
                    $lines->push('(Chưa ghi nội dung thắc mắc)');
                }

                return [
                    'field_id' => $m->field_id,
                    'review' => $red ? 'expert' : 'question',
                    'author' => $m->creator?->name ?? 'Không rõ',
                    'text' => $lines->isEmpty() ? null
                        : $lines->prepend($red ? 'Thắc mắc chờ chuyên gia' : 'Nghi ngờ / nhờ xem chéo')->implode("\n"),
                ];
            })->values();
    }

    public static function markdown(array $form): string
    {
        $lines = ['# '.$form['title'], ''];
        foreach (collect($form['fields'])->groupBy('section') as $section => $fields) {
            $lines[] = '## '.($form['sections'][$section] ?? ($section ?: 'Thông tin phiếu'));
            foreach ($fields as $f) {
                $lines[] = '**'.$f['label'].'**';
                $lines[] = '<!-- ocr-field '.$f['field_key'].' -->';
                foreach (explode("\n", (string) $f['value']) as $line) {
                    $lines[] = '> '.$line;
                }
                $lines[] = '';
            }
        }
        $lines[] = '<!-- ocr-template '.$form['template_id'].' '.$form['template_version'].' -->';
        $lines[] = '<!-- Phiếu #'.$form['id'].' · bản chụp v'.$form['version'].' · người duyệt '.implode(', ', array_unique(array_column($form['fields'], 'reviewed_by'))).' -->';

        return implode("\n", $lines)."\n";
    }

    public function files(Collection $forms, array $formats): array
    {
        $files = [];
        foreach ($forms as $form) {
            $draft = $form['draft'] ?? false;
            $name = 'phieu-'.$form['id'].($draft ? '-nhap' : '-v'.$form['version']);
            if (in_array('md', $formats, true)) {
                $files[$name.'.md'] = self::markdown($form);
            }
            if (in_array('docx', $formats, true)) {
                $files[$name.'.docx'] = $draft
                    ? $this->client->exportDraftDocx($form['template_id'], ['forms' => [$form]])
                    : $this->client->exportDocx($form['template_id'], ['forms' => [$form]]);
            }
            if (in_array('json', $formats, true)) {
                $files[$name.'.json'] = json_encode($form, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }
        }
        if (in_array('xlsx', $formats, true)) {
            $files['phieu.xlsx'] = $this->client->exportXlsx(['forms_by_template' => $forms->groupBy('template_id')->toArray()]);
        }
        if (in_array('training', $formats, true)) {
            $pages = [];
            foreach ($forms->where('has_scan', true) as $form) {
                foreach (collect($form['fields'])->whereNotNull('bbox_norm')->groupBy('page_no') as $pageNo => $items) {
                    $page = $this->images->show(Request::create('/', 'GET', ['variant' => 'aligned']), LabelOcrForm::findOrFail($form['id']), $pageNo);
                    $pages[] = ['image' => base64_encode($page->getContent()), 'items' => $items->map(fn ($f) => [
                        'id' => $f['id'], 'value' => $f['value'], 'bbox_norm' => $f['bbox_norm'],
                    ])->values()->all()];
                }
            }
            abort_if(empty($pages), 422, 'Chưa có ảnh với khung đã duyệt để huấn luyện.');
            $files['huan-luyen.zip'] = $this->client->exportTraining(['pages' => $pages]);
        }
        if (in_array('knowledge_files', $formats, true)) {
            $sections = [];
            $jsonl = [];
            foreach ($this->knowledgeGroups($forms) as $source => $group) {
                $section = basename($source);
                $sections[$section][] = '## '.$group['title'];
                foreach ($group['answers'] as $answer) {
                    $sections[$section][] = $answer['text'];
                    $jsonl[] = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
            }
            abort_if(empty($sections), 422, 'Chưa có câu trả lời để xuất tri thức.');
            $files['tri-thuc.jsonl'] = implode("\n", $jsonl)."\n";
            foreach ($sections as $key => $lines) {
                $name = \Illuminate\Support\Str::slug((string) $key) ?: substr(sha1($key), 0, 12);
                $files['tri-thuc-'.$name.'.md'] = implode("\n\n", $lines)."\n";
            }
        }
        return $files;
    }

    private function knowledgeGroups(Collection $forms): array
    {
        $groups = [];
        foreach ($forms as $form) {
            foreach ($form['fields'] as $field) {
                if (! $field['knowledge'] || trim((string) $field['value']) === '') {
                    continue;
                }
                $section = $field['section'] ?: 'chung';
                $source = 'ocr/'.$form['template_id'].'/'.$section;
                $groups[$source]['title'] = $form['title'].' · '.($form['sections'][$section] ?? $section);
                $groups[$source]['answers'][$form['id'].'/'.$field['id']] = [
                    'form_id' => $form['id'], 'ma_phieu' => $form['code'], 'ma_cau' => $field['field_key'],
                    'nguon' => $form['audience'], 'dia_ban' => $form['location'],
                    'text' => $field['label'].' — '.$field['value'],
                ];
            }
        }
        return $groups;
    }

    public function publish(Collection $forms, int $kbId): void
    {
        $kb = LabelKnowledgeBase::where('status', 'active')->lockForUpdate()->findOrFail($kbId);
        $groups = $this->knowledgeGroups($forms);
        $old = $kb->documents()->where('source_type', 'ocr_phieu')->with('chunks')->get()->keyBy('source');
        $affected = $forms->pluck('id')->all();
        foreach ($old as $source => $doc) {
            foreach ($doc->chunks as $chunk) {
                $answer = $chunk->metadata;
                if (! isset($answer['form_id'], $answer['ma_cau'], $answer['text'])) {
                    continue;
                }
                if (in_array($answer['form_id'], $affected, true)) {
                    $groups[$source]['title'] ??= $doc->title;
                }
            }
        }
        abort_if(empty($groups), 422, 'Không có câu trả lời đủ điều kiện nạp kho tri thức.');
        foreach ($groups as $source => $group) {
            $doc = $old->get($source) ?? $kb->documents()->make(['source' => $source, 'created_by' => Auth::id()]);
            $answers = collect($doc->exists ? $doc->chunks : [])->pluck('metadata')->filter(fn ($a) =>
                isset($a['form_id'], $a['ma_cau']) && ! in_array($a['form_id'], $affected, true))
                ->keyBy(fn ($a) => $a['form_id'].'/'.$a['ma_cau']);
            foreach ($group['answers'] ?? [] as $a) {
                $answers->put($a['form_id'].'/'.$a['ma_cau'], $a);
            }
            if ($doc->exists) {
                $doc->chunks()->delete();
            }
            if ($answers->isEmpty()) {
                $doc->delete();
                continue;
            }
            $doc->fill(['source_type' => 'ocr_phieu', 'status' => 'active', 'title' => mb_substr($group['title'], 0, 255),
                'content' => $answers->pluck('text')->implode("\n\n")])->save();
            $index = 0;
            foreach ($answers as $answer) {
                foreach (explode('. ', $answer['text']) as $sentence) {
                    $sentence = trim($sentence);
                    if ($sentence === '') {
                        continue;
                    }
                    $doc->chunks()->create(['content' => $sentence, 'chunk_text' => $sentence, 'chunk_index' => $index,
                        'token_count' => str_word_count($sentence), 'vector_id' => 'vec_'.$doc->id.'_'.(++$index),
                        'status' => 'indexed', 'metadata' => $answer]);
                }
            }
        }
    }

    public function download(array $files)
    {
        if (count($files) === 1) {
            $name = array_key_first($files);
            $mime = ['json'=>'application/json', 'md'=>'text/markdown; charset=utf-8', 'zip'=>'application/zip',
                'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            return response($files[$name], 200, ['Content-Type' => $mime[pathinfo($name, PATHINFO_EXTENSION)],
                'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Cache-Control'=>'private, no-store']);
        }
        $path = tempnam(sys_get_temp_dir(), 'ocr-');
        try {
            $zip = new ZipArchive();
            abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500);
            foreach ($files as $name => $content) {
                abort_unless($zip->addFromString($name, $content), 500);
            }
            abort_unless($zip->close(), 500);
            return response()->download($path, 'du-lieu-ocr.zip', ['Cache-Control'=>'private, no-store'])->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }
}
