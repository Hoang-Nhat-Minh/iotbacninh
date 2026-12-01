<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use App\Services\Ocr\OcrTemplateVersionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OcrTemplateLayoutController extends Controller
{
    public function image(LabelOcrTemplate $template, int $page, OcrServiceClient $client)
    {
        abort_unless($page >= 1 && $page <= $template->pages, 404);
        $reference = $template->schema['reference_images'][$page] ?? null;
        if ($reference && preg_match('~^references/[a-zA-Z0-9]+\.png$~D', $reference)) {
            abort_unless(Storage::disk('ocr')->exists($reference), 404);
            $bytes = Storage::disk('ocr')->get($reference);
        } elseif (empty($template->schema['custom'])) {
            try {
                $bytes = $client->getTemplatePageImage($template->template_id, $page);
            } catch (OcrServiceException $e) {
                abort($e->statusCode === 404 ? 404 : 503, 'Không tải được ảnh mẫu.');
            }
        } else {
            [$w, $h] = $template->schema['page_size_px'] ?? [1654, 2339];
            $im = imagecreate(min(5000, max(1, $w)), min(5000, max(1, $h)));
            imagecolorallocate($im, 255, 255, 255);
            ob_start();
            imagepng($im);
            $bytes = ob_get_clean();
        }
        return response($bytes, 200, ['Content-Type'=>'image/png', 'Cache-Control'=>'private, no-store']);
    }

    public function reference(Request $request, LabelOcrTemplate $template, int $page, OcrTemplateVersionService $versions)
    {
        abort_unless($page >= 1 && $page <= $template->pages, 404);
        $request->validate(['image'=>'required|file|mimes:png|max:8192|dimensions:max_width=5000,max_height=5000']);
        $path = $request->file('image')->store('references', 'ocr');
        abort_unless($path, 503);
        try {
            $schema = $template->schema;
            $schema['reference_images'][$page] = $path;
            $saved = $versions->save($template, ['schema'=>$schema], true);
        } catch (\Throwable $e) {
            Storage::disk('ocr')->delete($path);
            throw $e;
        }
        return redirect()->route('labeler.ocr.templates.show', ['template'=>$saved, 'page'=>$page]);
    }

    public function save(Request $request, LabelOcrTemplate $template, int $page, OcrTemplateVersionService $versions)
    {
        $data = $request->validate(['boxes'=>'required|array|max:1000', 'boxes.*.id'=>'required|string|distinct',
            'boxes.*.bbox'=>'required|array|size:4', 'boxes.*.bbox.*'=>'required|integer|min:0']);
        abort_unless($page >= 1 && $page <= $template->pages, 404);
        $boxes = collect($data['boxes'])->keyBy('id');
        $schema = $template->schema;
        [$width, $height] = $schema['page_size_px'] ?? [1654, 2339];
        foreach ($schema['fields'] as &$field) {
            if (($field['page'] ?? 1) != $page || ! $boxes->has($field['id'])) {
                continue;
            }
            $bbox = $boxes->pull($field['id'])['bbox'];
            abort_unless(array_is_list($bbox), 422);
            [$x,$y,$w,$h] = $bbox;
            abort_unless($w > 0 && $h > 0 && $x+$w <= $width && $y+$h <= $height, 422, 'Khung nằm ngoài trang.');
            $field['bbox'] = array_map('intval', $bbox);
        }
        unset($field);
        abort_unless($boxes->isEmpty(), 422, 'Không tìm thấy trường trên trang này.');
        $saved = $versions->save($template, ['schema'=>$schema], true);

        return response()->json(['url'=>route('labeler.ocr.templates.show', ['template'=>$saved, 'page'=>$page])]);
    }

    public function import(Request $request, LabelOcrTemplate $template, OcrFormStatusService $status, OcrPermissionService $permissions)
    {
        $request->validate(['markdown'=>'required|file|max:2048']);
        $md = str_replace("\r\n", "\n", $request->file('markdown')->get());
        abort_unless(mb_check_encoding($md, 'UTF-8'), 422, 'Markdown phải dùng UTF-8.');
        if (preg_match('/^<!-- ocr-template (\S+) (\S+) -->$/m', $md, $m)) {
            abort_unless($m[1] === $template->template_id && $m[2] === $template->version, 422, 'Markdown thuộc phiên bản mẫu khác.');
        }
        preg_match_all('/^<!-- ocr-field ([\w.-]+) -->\n((?:^>[^\n]*(?:\n|$))+)/m', $md, $matches, PREG_SET_ORDER);
        abort_if(empty($matches), 422, 'Thiếu mã trường ocr-field của bản Markdown đã xuất.');
        return DB::transaction(function () use ($matches, $template, $request, $permissions, $status) {
            $form = LabelOcrForm::create(['template_id'=>$template->template_id, 'template_version'=>$template->version,
                'status'=>'ready', 'created_by'=>$request->user()->id, 'meta'=>['source'=>'markdown']]);
            abort_unless($permissions->canAccessForm($request->user(), $form), 403);
            $canViewPii = $permissions->canViewPii($request->user());
            $seen = [];
            for ($i = 1; $i <= $template->pages; $i++) {
                $form->pages()->create(['page_no'=>$i, 'original_path'=>'', 'status'=>'ready']);
            }
            foreach ($matches as [, $key, $block]) {
                $def = $status->resolveFieldView($template, $key);
                abort_if(! $def || isset($seen[$key]) || ! in_array($key, $this->fieldKeys($def), true), 422, 'Mã trường lặp hoặc sai mẫu.');
                abort_if(! $canViewPii && $status->isFieldPii($template, $key), 403);
                $seen[$key] = true;
                $value = preg_replace('/^> ?/m', '', rtrim($block, "\n"));
                abort_if(mb_strlen($value) > 65000, 422, 'Giá trị quá dài.');
                $field = $form->fields()->create(['field_key'=>$key,'page_no'=>$def['page'] ?? 1,'value'=>$value,'status'=>'edited']);
                $field->events()->create(['action'=>'edit','new_value'=>$value,'user_id'=>$request->user()->id,'meta'=>['source'=>'markdown']]);
            }
            foreach ($template->schema['fields'] ?? [] as $definition) {
                foreach ($this->fieldKeys($definition) as $key) {
                    if (! isset($seen[$key])) {
                        $def = $status->resolveFieldView($template, $key);
                        $form->fields()->create(['field_key'=>$key, 'page_no'=>$def['page'] ?? 1, 'status'=>'pending']);
                    }
                }
            }
            return redirect()->route('labeler.ocr.forms.show', $form);
        });
    }

    private function fieldKeys(array $def): array
    {
        if (empty($def['rows'])) {
            return [$def['id']];
        }
        $keys = [];
        foreach ($def['rows'] ?? [] as $row) {
            if (! isset($row['value'])) {
                continue;
            }
            $rowKey = $def['id'].'.'.$row['value'];
            if (($def['type'] ?? '') === 'checkbox_matrix' || ($def['type'] ?? '') === 'checkbox_group') {
                $keys[] = $rowKey;
                continue;
            }
            foreach ($def['columns'] ?? [] as $col) {
                $keys[] = $rowKey.'.'.(is_array($col) ? $col['value'] : $col);
            }
        }
        return $keys;
    }
}
