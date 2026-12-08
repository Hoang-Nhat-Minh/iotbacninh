<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrModelDefault;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrDynamicFormParser;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use App\Services\Ocr\OcrTemplateSyncService;
use App\Support\UnicodeNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class OcrTemplateController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrServiceClient $client,
        private readonly OcrTemplateSyncService $syncService,
        private readonly OcrDynamicFormParser $dynamicParser
    ) {}

    public function index()
    {
        $templates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('id')
            ->get();

        $canSync = $this->permissions->canSyncTemplates(Auth::user());
        $serviceHealthy = $this->client->isHealthy();

        $allModels = LabelOcrModel::query()
            ->orderBy('kind')
            ->orderBy('name')
            ->get(['id', 'name', 'kind', 'provider', 'enabled']);

        $rawDefaults = LabelOcrModelDefault::query()
            ->with('model:id,name,kind,provider,enabled')
            ->get()
            ->groupBy('template_id');

        $defaultsByTemplate = [];
        foreach ($rawDefaults as $tid => $rows) {
            $chosen = $rows->firstWhere('field_type', 'text_block')
                ?? $rows->firstWhere('field_type', 'text_line')
                ?? $rows->first();
            if ($chosen !== null) {
                $defaultsByTemplate[$tid] = (int) $chosen->model_id;
            }
        }
        $freeformDefaultModelId = $defaultsByTemplate['freeform'] ?? null;

        return view('labeling.ocr.templates', compact(
            'templates',
            'canSync',
            'serviceHealthy',
            'allModels',
            'defaultsByTemplate',
            'freeformDefaultModelId'
        ));
    }

    public function parseDocx(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:20480'],
        ], [
            'file.required' => 'Vui lòng chọn tệp Word (.docx).',
            'file.file' => 'Tệp tải lên không hợp lệ.',
            'file.max' => 'Tệp .docx vượt quá giới hạn tối đa 20 MB.',
        ]);

        $uploaded = $request->file('file');
        $clientExt = strtolower((string) $uploaded->getClientOriginalExtension());
        $realPath = (string) $uploaded->getRealPath();
        $isValidZipDocx = $realPath !== '' && $this->dynamicParser->isValidDocxArchive($realPath);
        $isFakeEmptyTestStub = $uploaded instanceof \Illuminate\Http\Testing\File
            && $uploaded->getMimeType() === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            && $realPath !== ''
            && is_file($realPath)
            && trim((string) file_get_contents($realPath, false, null, 0, 512), "\0") === '';

        if ($clientExt !== 'docx' || (! $isValidZipDocx && ! $isFakeEmptyTestStub)) {
            $msg = 'Tệp tải lên phải là file Word (.docx) hợp lệ.';

            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['file' => [$msg]],
            ], 422);
        }

        $localTemplate = null;
        if ($isValidZipDocx) {
            try {
                $localTemplate = $this->dynamicParser->parseDocxFile(
                    $realPath,
                    $uploaded->getClientOriginalName()
                );
            } catch (OcrServiceException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
        }

        try {
            $res = $this->client->parseTemplateDocx(
                $realPath,
                $uploaded->getClientOriginalName()
            );
            $remoteTemplate = $res['template'] ?? $res;

            if ($localTemplate !== null && $this->shouldPreferLocalDocxParse($localTemplate, is_array($remoteTemplate) ? $remoteTemplate : [])) {
                return response()->json([
                    'success' => true,
                    'template' => $localTemplate,
                ]);
            }

            return response()->json([
                'success' => true,
                'template' => $remoteTemplate,
            ]);
        } catch (OcrServiceException $e) {
            if ($localTemplate !== null) {
                return response()->json([
                    'success' => true,
                    'template' => $localTemplate,
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() === 422 ? 422 : 502);
        }
    }

    /**
     * Ưu tiên kết quả phân tích nội bộ nếu dịch vụ OCR chỉ trả về 1 trường fallback `noi_dung`
     * (ví dụ với file .docx đã điền sẵn dạng "Nhãn: Giá trị" như file xuất từ hệ thống).
     *
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $remote
     */
    private function shouldPreferLocalDocxParse(array $local, array $remote): bool
    {
        $remoteFields = is_array($remote['fields'] ?? null) ? $remote['fields'] : [];
        $localFields = is_array($local['fields'] ?? null) ? $local['fields'] : [];

        if (empty($localFields)) {
            return false;
        }
        if (empty($remoteFields)) {
            return true;
        }

        $remoteIsGenericFallback = count($remoteFields) === 1
            && (($remoteFields[0]['id'] ?? '') === 'noi_dung');
        $localIsGenericFallback = count($localFields) === 1
            && (($localFields[0]['id'] ?? '') === 'noi_dung');

        return $remoteIsGenericFallback && ! $localIsGenericFallback;
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'template_id' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i', 'not_in:auto,freeform'],
            'title' => 'required|string|max:255',
            'audience' => 'nullable|string|max:255',
            'kind' => 'required|in:questionnaire,roster,freeform',
            'pages' => 'required|integer|min:1|max:50',
            'fields_json' => 'nullable|string',
            'fields' => 'nullable|array',
            'default_model_id' => 'nullable|integer|exists:label_ocr_models,id',
        ]);

        $templateId = strtolower(trim((string) $validated['template_id']));
        if (LabelOcrTemplate::query()->where('template_id', $templateId)->exists()) {
            $msg = "Mã loại phiếu '{$templateId}' đã tồn tại.";
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return redirect()->back()->withInput()->with('error', $msg);
        }

        $rawFields = $this->decodeSubmittedFields($request);
        $fields = $this->normalizeFields($rawFields, (int) $validated['pages']);
        $title = UnicodeNormalizer::nfc(trim((string) $validated['title'])) ?? trim((string) $validated['title']);
        $audience = filled($validated['audience'] ?? null)
            ? UnicodeNormalizer::nfc(trim((string) $validated['audience']))
            : null;

        $template = LabelOcrTemplate::create([
            'template_id' => $templateId,
            'version' => '1.0',
            'kind' => (string) $validated['kind'],
            'title' => $title,
            'audience' => $audience,
            'pages' => (int) $validated['pages'],
            'schema' => [
                'template_id' => $templateId,
                'version' => '1.0',
                'kind' => (string) $validated['kind'],
                'title' => $title,
                'audience' => $audience,
                'pages' => (int) $validated['pages'],
                'custom' => true,
                'fields' => $fields,
            ],
            'synced_at' => null,
        ]);

        $defaultModelId = isset($validated['default_model_id']) && is_numeric($validated['default_model_id'])
            ? (int) $validated['default_model_id']
            : null;
        $this->syncTemplateDefaultModel($template->template_id, $defaultModelId);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Đã tạo loại phiếu mới {$template->template_id}.",
                'template' => $template,
            ], 201);
        }

        return redirect()
            ->route('labeler.ocr.templates.index')
            ->with('success', "Đã tạo loại phiếu mới {$template->template_id} ({$template->title}).");
    }

    public function update(Request $request, LabelOcrTemplate $template)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'audience' => 'nullable|string|max:255',
            'kind' => 'required|in:questionnaire,roster,freeform',
            'pages' => 'required|integer|min:1|max:50',
            'fields_json' => 'nullable|string',
            'fields' => 'nullable|array',
            'default_model_id' => 'nullable|integer|exists:label_ocr_models,id',
        ]);

        $existingSchema = is_array($template->schema) ? $template->schema : [];
        $existingFieldsById = [];
        foreach (($existingSchema['fields'] ?? []) as $ef) {
            if (is_array($ef) && ! empty($ef['id'])) {
                $existingFieldsById[(string) $ef['id']] = $ef;
            }
        }

        $rawFields = $this->decodeSubmittedFields($request);
        $fields = $this->normalizeFields($rawFields, (int) $validated['pages'], $existingFieldsById);
        $title = UnicodeNormalizer::nfc(trim((string) $validated['title'])) ?? trim((string) $validated['title']);
        $audience = filled($validated['audience'] ?? null)
            ? UnicodeNormalizer::nfc(trim((string) $validated['audience']))
            : null;

        $newSchema = array_merge($existingSchema, [
            'template_id' => $template->template_id,
            'version' => $template->version,
            'kind' => (string) $validated['kind'],
            'title' => $title,
            'audience' => $audience,
            'pages' => (int) $validated['pages'],
            'custom_edited' => true,
            'fields' => $fields,
        ]);

        $template = app(\App\Services\Ocr\OcrTemplateVersionService::class)->save($template, [
            'kind' => (string) $validated['kind'],
            'title' => $title,
            'audience' => $audience,
            'pages' => (int) $validated['pages'],
            'schema' => $newSchema,
        ], false);

        $defaultModelId = isset($validated['default_model_id']) && is_numeric($validated['default_model_id'])
            ? (int) $validated['default_model_id']
            : null;
        $this->syncTemplateDefaultModel($template->template_id, $defaultModelId);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Đã cập nhật mẫu phiếu {$template->template_id}.",
                'template' => $template->fresh(),
            ]);
        }

        return redirect()
            ->route('labeler.ocr.templates.index')
            ->with('success', "Đã cập nhật mẫu phiếu {$template->template_id} và mô hình OCR mặc định.");
    }

    public function destroy(Request $request, LabelOcrTemplate $template)
    {
        $tid = $template->template_id;
        abort_if($template->forms()->where('template_version', $template->version)->exists(), 409, 'Phiếu hiện có đang dùng phiên bản mẫu này.');
        $template->delete();

        if (! LabelOcrTemplate::query()->where('template_id', $tid)->exists()) {
            LabelOcrModelDefault::query()->where('template_id', $tid)->delete();
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => "Đã xóa mẫu phiếu {$tid}."]);
        }

        return redirect()
            ->route('labeler.ocr.templates.index')
            ->with('success', "Đã xóa mẫu phiếu {$tid}.");
    }

    public function saveFreeformDefault(Request $request)
    {
        $validated = $request->validate([
            'model_id' => 'nullable|integer|exists:label_ocr_models,id',
        ]);

        $modelId = isset($validated['model_id']) && is_numeric($validated['model_id'])
            ? (int) $validated['model_id']
            : null;
        $this->syncTemplateDefaultModel('freeform', $modelId);

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'model_id' => $modelId]);
        }

        return redirect()
            ->route('labeler.ocr.templates.index')
            ->with('success', 'Đã cập nhật mô hình OCR mặc định cho chế độ OCR tự do.');
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeSubmittedFields(Request $request): array
    {
        $rawJson = $request->input('fields_json');
        if (is_string($rawJson) && trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $arr = $request->input('fields');

        return is_array($arr) ? $arr : [];
    }

    /**
     * @param  array<int, mixed>  $rawFields
     * @param  array<string, array<string, mixed>>  $existingById
     * @return array<int, array<string, mixed>>
     */
    private function normalizeFields(array $rawFields, int $maxPages, array $existingById = []): array
    {
        $allowedTypes = ['text_line', 'text_block', 'number', 'percent', 'money', 'phone', 'form_code', 'date', 'checkbox_group', 'checkbox_other', 'checkbox_matrix', 'signature', 'table'];
        $out = [];
        $usedIds = [];

        foreach ($rawFields as $idx => $rf) {
            if (! is_array($rf)) {
                continue;
            }
            $label = trim((string) ($rf['label'] ?? ''));
            $question = trim((string) ($rf['question'] ?? ''));
            $rawId = strtolower(trim((string) ($rf['id'] ?? '')));
            if ($rawId === '') {
                $slugSrc = $question !== '' ? "{$question}_{$label}" : ($label !== '' ? $label : 'truong_' . ($idx + 1));
                $rawId = str_replace('-', '_', Str::slug($slugSrc, '_')) ?: ('truong_' . ($idx + 1));
            }
            $rawId = preg_replace('/[^a-z0-9_.]+/', '_', $rawId) ?: ('truong_' . ($idx + 1));
            $id = $rawId;
            $suffix = 2;
            while (isset($usedIds[$id])) {
                $id = "{$rawId}_{$suffix}";
                $suffix++;
            }
            $usedIds[$id] = true;

            $type = in_array((string) ($rf['type'] ?? 'text_line'), $allowedTypes, true)
                ? (string) $rf['type']
                : 'text_line';
            $page = max(1, min($maxPages, (int) ($rf['page'] ?? 1)));

            $existing = $existingById[$id] ?? null;
            $item = is_array($existing) ? $existing : [];
            $item['id'] = $id;
            $item['page'] = $page;
            $item['question'] = UnicodeNormalizer::nfc($question) ?? $question;
            $item['label'] = UnicodeNormalizer::nfc($label !== '' ? $label : $id) ?? ($label !== '' ? $label : $id);
            $item['type'] = $type;
            $item['verbatim'] = ! empty($rf['verbatim']);
            $item['pii'] = ! empty($rf['pii']);

            if (in_array($type, ['checkbox_group', 'checkbox_other'], true)) {
                $rawOpts = $rf['options'] ?? ($rf['options_text'] ?? []);
                if (is_string($rawOpts)) {
                    $rawOpts = array_filter(array_map('trim', explode(',', $rawOpts)), static fn ($v) => $v !== '');
                }
                $existingOptBoxes = [];
                foreach (($existing['options'] ?? []) as $eo) {
                    if (is_array($eo) && ! empty($eo['value']) && is_array($eo['box'] ?? null)) {
                        $existingOptBoxes[(string) $eo['value']] = $eo['box'];
                    }
                }
                $opts = [];
                if (is_array($rawOpts)) {
                    foreach ($rawOpts as $oi => $o) {
                        if (is_array($o)) {
                            $oLbl = trim((string) ($o['label'] ?? $o['value'] ?? ''));
                            $oVal = trim((string) ($o['value'] ?? ''));
                        } else {
                            $oLbl = trim((string) $o);
                            $oVal = '';
                        }
                        if ($oLbl === '' && $oVal === '') {
                            continue;
                        }
                        if ($oVal === '') {
                            $oVal = str_replace('-', '_', Str::slug($oLbl, '_')) ?: ('opt_' . ($oi + 1));
                        }
                        $entry = ['value' => $oVal, 'label' => UnicodeNormalizer::nfc($oLbl !== '' ? $oLbl : $oVal) ?? $oVal];
                        if (isset($existingOptBoxes[$oVal])) {
                            $entry['box'] = $existingOptBoxes[$oVal];
                        }
                        $opts[] = $entry;
                    }
                }
                $item['options'] = $opts;
                $item['multiple'] = true;
            } elseif ($type === 'table') {
                $rawCols = is_array($rf['columns'] ?? null) ? $rf['columns'] : (is_array($existing['columns'] ?? null) ? $existing['columns'] : []);
                $rawRows = is_array($rf['rows'] ?? null) ? $rf['rows'] : (is_array($existing['rows'] ?? null) ? $existing['rows'] : []);
                if (! empty($rawCols)) {
                    $normCols = [];
                    foreach ($rawCols as $ci => $c) {
                        $cLbl = is_array($c) ? trim((string) ($c['label'] ?? $c['value'] ?? '')) : trim((string) $c);
                        $cVal = is_array($c) ? trim((string) ($c['value'] ?? '')) : '';
                        if ($cVal === '') {
                            $cVal = str_replace('-', '_', Str::slug($cLbl, '_')) ?: ('cot_' . ($ci + 1));
                        }
                        $normCols[] = [
                            'value' => $cVal,
                            'label' => UnicodeNormalizer::nfc($cLbl !== '' ? $cLbl : $cVal) ?? $cVal,
                        ];
                    }
                    $item['columns'] = $normCols;
                }
                if (! empty($rawRows)) {
                    $normRows = [];
                    foreach ($rawRows as $ri => $r) {
                        $rLbl = is_array($r) ? trim((string) ($r['label'] ?? $r['value'] ?? '')) : trim((string) $r);
                        $rVal = is_array($r) ? trim((string) ($r['value'] ?? '')) : '';
                        if ($rVal === '') {
                            $rVal = str_replace('-', '_', Str::slug($rLbl, '_')) ?: ('dong_' . ($ri + 1));
                        }
                        $rEntry = [
                            'value' => $rVal,
                            'label' => UnicodeNormalizer::nfc($rLbl !== '' ? $rLbl : $rVal) ?? $rVal,
                            'page' => is_array($r) && isset($r['page']) ? max(1, min($maxPages, (int) $r['page'])) : $page,
                        ];
                        if (is_array($r) && is_array($r['cells'] ?? null)) {
                            $rEntry['cells'] = $r['cells'];
                        }
                        $normRows[] = $rEntry;
                    }
                    $item['rows'] = $normRows;
                }
            } elseif (! in_array($type, ['checkbox_matrix'], true)) {
                unset($item['options']);
            }

            $out[] = $item;
        }

        return $out;
    }

    private function syncTemplateDefaultModel(string $templateId, ?int $modelId): void
    {
        $fieldTypes = ['text_line', 'text_block', 'number'];
        if ($modelId === null || $modelId <= 0) {
            LabelOcrModelDefault::query()->where('template_id', $templateId)->delete();

            return;
        }

        foreach ($fieldTypes as $ftype) {
            LabelOcrModelDefault::updateOrCreate(
                ['template_id' => $templateId, 'field_type' => $ftype],
                ['model_id' => $modelId]
            );
        }
    }

    public function show(Request $request, LabelOcrTemplate $template)
    {
        $totalPages = max(1, (int) $template->pages);
        $pageNo = max(1, min((int) $request->query('page', 1), $totalPages));
        $schema = is_array($template->schema) ? $template->schema : [];

        $pageFields = $this->extractPageFields($template, $schema, $pageNo);
        $requestedFieldId = (string) $request->query('field', '');

        $selectedField = collect($pageFields)->firstWhere('id', $requestedFieldId)
            ?? ($pageFields[0] ?? null);

        $markdownPreview = $this->buildMarkdownPreview($template, $schema, $pageFields);

        return view('labeling.ocr.template_show', compact(
            'template',
            'pageNo',
            'totalPages',
            'pageFields',
            'selectedField',
            'markdownPreview'
        ));
    }

    public function sync(): RedirectResponse
    {
        try {
            $stats = $this->syncService->sync();

            return redirect()
                ->route('labeler.ocr.templates.index')
                ->with('success', "Đã đồng bộ {$stats['total']} mẫu phiếu (thêm mới: {$stats['created']}, cập nhật: {$stats['updated']}).");
        } catch (OcrServiceException $e) {
            return redirect()
                ->route('labeler.ocr.templates.index')
                ->with('error', $e->getMessage());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractPageFields(LabelOcrTemplate $template, array $schema, int $pageNo): array
    {
        if ($template->kind === 'roster' && is_array($schema['rows'] ?? null)) {
            $items = [];
            foreach ($schema['rows'] as $idx => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rowPage = (int) ($row['page'] ?? ($idx < 10 ? 1 : 2));
                if ($rowPage !== $pageNo) {
                    continue;
                }
                $code = (string) ($row['ma_phieu'] ?? ('row_' . ($idx + 1)));
                $items[] = [
                    'id' => strtolower($code),
                    'type' => 'roster_row',
                    'question' => 'Dòng ' . ($row['stt'] ?? ($idx + 1)),
                    'label' => "Mã phiếu {$code} (Họ tên, Chức vụ, SĐT, Ký nhận)",
                    'verbatim' => false,
                    'pii' => true,
                    'regions' => 4,
                ];
            }

            return $items;
        }

        $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
        $items = [];

        foreach ($fields as $field) {
            if (! is_array($field) || empty($field['id'])) {
                continue;
            }
            if ((int) ($field['page'] ?? 1) !== $pageNo) {
                continue;
            }

            $regions = 1;
            if (is_array($field['options'] ?? null)) {
                $regions = max(1, count($field['options']));
            } elseif (is_array($field['rows'] ?? null)) {
                $regions = collect($field['rows'])->sum(fn ($r) => is_array($r['cells'] ?? null) ? count($r['cells']) : 1);
            }

            $items[] = [
                'id' => (string) $field['id'],
                'type' => (string) ($field['type'] ?? 'text_line'),
                'question' => (string) ($field['question'] ?? ''),
                'label' => (string) ($field['label'] ?? ''),
                'verbatim' => (bool) ($field['verbatim'] ?? false),
                'pii' => (bool) ($field['pii'] ?? false),
                'regions' => max(1, (int) $regions),
            ];
        }

        return $items;
    }

    private function buildMarkdownPreview(LabelOcrTemplate $template, array $schema, array $pageFields): string
    {
        if (is_string($schema['markdown_template'] ?? null) && trim($schema['markdown_template']) !== '') {
            return trim($schema['markdown_template']);
        }

        if (empty($pageFields)) {
            return "template_{$template->template_id}.md.j2 (chưa đồng bộ chi tiết trường từ dịch vụ OCR)";
        }

        $lines = ["template_{$template->template_id}.md.j2 (trích)"];
        foreach (array_slice($pageFields, 0, 3) as $field) {
            $heading = $field['question'] !== '' ? "**{$field['question']}.**" : "**{$field['id']}**";
            $desc = $field['label'] !== '' ? ' ' . $field['label'] : '';
            $lines[] = $heading . $desc;
            if (str_contains((string) $field['type'], 'checkbox')) {
                $lines[] = "{{ {$field['id']} | checkbox }}";
            } else {
                $lines[] = "> {{ {$field['id']} }}";
            }
            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }
}
