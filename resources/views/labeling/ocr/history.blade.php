@extends('layouts.labeler')
@section('title', 'Lịch sử đối soát')
@section('content')
<div class="container-fluid py-3">
    <a href="{{ route('labeler.ocr.forms.show', $form) }}">← Đối soát phiếu {{ $form->code ?: $form->id }}</a>
    <h4 class="my-3">Lịch sử đối soát</h4>
    @include('labeling.ocr.partials.alerts')
    <form method="get" class="d-flex gap-2 mb-3">
        <select name="field" aria-label="Lọc theo trường" class="form-select">
            <option value="">Tất cả trường</option>
            @foreach ($fields as $field)
                <option value="{{ $field->id }}" @selected(request('field') == $field->id)>{{ $field->field_key }}</option>
            @endforeach
        </select>
        <select name="user" aria-label="Lọc theo người sửa" class="form-select">
            <option value="">Tất cả người sửa</option>
            @foreach ($authors as $author)
                <option value="{{ $author->id }}" @selected(request('user') == $author->id)>{{ $author->name }}</option>
            @endforeach
        </select>
        <button class="btn btn-primary">Lọc</button>
    </form>
    @forelse ($events as $event)
        @php($field = $fields[$event->field_id])
        <article class="card p-3 mb-2">
            <strong>{{ $field->field_key }} · {{ ['ocr'=>'OCR', 'edit'=>'Sửa', 'review'=>'Duyệt', 'restore'=>'Khôi phục'][$event->action] ?? $event->action }}</strong>
            <small>{{ $event->user?->name ?? 'Hệ thống OCR' }} · {{ $event->created_at }}</small>
            <del class="text-danger text-break">{{ $event->old_value }}</del>
            <ins class="text-success text-break">{{ $event->new_value }}</ins>
            <details><summary>So với bản hiện tại</summary><p class="text-break">{{ $field->value }}</p></details>
            <form action="{{ route('labeler.ocr.forms.restore', $form) }}" method="post">
                @csrf <button name="event_id" value="{{ $event->id }}" class="btn btn-sm btn-outline-primary">Khôi phục bản này</button>
            </form>
        </article>
    @empty <p>Chưa có sự kiện phù hợp.</p> @endforelse
    {{ $events->links() }}
    <h5 class="mt-4">Bản chụp khi xuất</h5>
    @forelse ($snapshots as $snapshot)
        <form action="{{ route('labeler.ocr.forms.restore', $form) }}" method="post" class="mb-2">
            @csrf v{{ $snapshot->version }} · {{ $snapshot->created_at }}
            <button class="btn btn-sm btn-outline-primary" name="snapshot_id" value="{{ $snapshot->id }}">Khôi phục các trường trong bản chụp</button>
        </form>
    @empty <p>Chưa có bản chụp.</p> @endforelse
    {{ $snapshots->links() }}
</div>
@endsection
