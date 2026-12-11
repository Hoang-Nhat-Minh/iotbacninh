<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrComment;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrMark;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use App\Support\UnicodeNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OcrMarkController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $statusService
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'form_id' => 'required|integer|exists:label_ocr_forms,id',
            'field_id' => 'nullable|integer|exists:label_ocr_fields,id',
            'color' => 'required|string|in:red,orange,green,purple',
            'char_range' => 'nullable|array|max:4',
            'char_range.*' => 'nullable|numeric',
            'bbox' => 'nullable|array|max:8',
            'bbox.*' => 'nullable|numeric',
            'comment' => 'nullable|string|max:2000',
        ]);

        $form = LabelOcrForm::findOrFail($validated['form_id']);
        $user = Auth::user();

        if (! empty($validated['field_id'])) {
            $field = LabelOcrField::findOrFail($validated['field_id']);
            if ($field->form_id !== $form->id) {
                abort(422, 'Trường được chọn không thuộc phiếu này.');
            }
        }

        $mark = LabelOcrMark::create([
            'form_id' => $form->id,
            'field_id' => $validated['field_id'] ?? null,
            'char_range' => $validated['char_range'] ?? null,
            'bbox' => $validated['bbox'] ?? null,
            'color' => $validated['color'],
            'created_by' => $user?->id,
        ]);

        if (! empty($validated['comment'])) {
            LabelOcrComment::create([
                'mark_id' => $mark->id,
                'user_id' => $user?->id,
                'body' => UnicodeNormalizer::nfc(trim($validated['comment'])),
            ]);
        }

        $formStatus = $this->statusService->refreshFormStatus($form);
        $mark->load(['creator:id,name', 'comments.user:id,name']);

        return response()->json([
            'success' => true,
            'form_status' => $formStatus,
            'mark' => [
                'id' => $mark->id,
                'field_id' => $mark->field_id,
                'char_range' => $mark->char_range,
                'bbox' => $mark->bbox,
                'color' => $mark->color,
                'created_by' => $mark->creator?->only(['id', 'name']),
                'resolved_at' => $mark->resolved_at?->toIso8601String(),
                'comments' => $mark->comments->map(fn ($c) => [
                    'id' => $c->id,
                    'body' => $c->body,
                    'user' => $c->user?->only(['id', 'name']),
                    'created_at' => $c->created_at?->format('H:i d/m'),
                ])->values(),
            ],
        ], 201);
    }

    public function storeComment(Request $request, LabelOcrMark $mark): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:2000',
        ]);

        $comment = LabelOcrComment::create([
            'mark_id' => $mark->id,
            'user_id' => Auth::id(),
            'body' => UnicodeNormalizer::nfc(trim($validated['body'])),
        ]);
        $comment->load('user:id,name');

        return response()->json([
            'success' => true,
            'comment' => [
                'id' => $comment->id,
                'body' => $comment->body,
                'user' => $comment->user?->only(['id', 'name']),
                'created_at' => $comment->created_at?->format('H:i d/m'),
            ],
        ], 201);
    }

    public function resolve(LabelOcrMark $mark): JsonResponse
    {
        $form = $mark->form;
        if ($mark->color === 'red' && ! $this->permissions->canApprove(Auth::user())) {
            abort(403, 'Chỉ Quản trị viên (chuyên gia duyệt) mới được đóng hoặc mở lại dấu đỏ cần hỏi lại.');
        }

        $mark->resolved_at = $mark->resolved_at === null ? now() : null;
        $mark->save();

        $formStatus = $form ? $this->statusService->refreshFormStatus($form) : null;

        return response()->json([
            'success' => true,
            'resolved_at' => $mark->resolved_at?->toIso8601String(),
            'form_status' => $formStatus,
        ]);
    }

    public function destroy(LabelOcrMark $mark): JsonResponse
    {
        $form = $mark->form;
        if ($mark->color === 'red' && ! $this->permissions->canApprove(Auth::user())) {
            abort(403, 'Chỉ Quản trị viên (chuyên gia duyệt) mới được xóa dấu đỏ cần hỏi lại.');
        }

        $mark->delete();
        $formStatus = $form ? $this->statusService->refreshFormStatus($form) : null;

        return response()->json([
            'success' => true,
            'form_status' => $formStatus,
        ]);
    }
}
