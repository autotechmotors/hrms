@forelse($documents as $document)
    @php
        $mime = (string) ($document->mime ?? '');
        $ext = strtoupper(pathinfo((string) $document->original_name, PATHINFO_EXTENSION) ?: 'FILE');
        $isImage = str_starts_with($mime, 'image/');
        $isPdf = $mime === 'application/pdf' || $ext === 'PDF';
        $size = $document->size
            ? ($document->size >= 1048576 ? round($document->size / 1048576, 1).' MB' : round($document->size / 1024, 1).' KB')
            : null;
    @endphp
    <article class="ef-doc">
        <div class="ef-doc-thumb{{ $isPdf ? ' is-pdf' : '' }}">
            @if($isImage && $canViewDocuments)
                <img src="{{ route('employees.documents.view', [$employee, $document]) }}" alt="" loading="lazy">
            @else
                {{ mb_substr($isPdf ? 'PDF' : $ext, 0, 4) }}
            @endif
        </div>
        <div class="ef-doc-copy">
            <b title="{{ $document->title }}">{{ $document->title }}</b>
            <small title="{{ $document->original_name }}">{{ $document->original_name }}@if($size) · {{ $size }}@endif</small>
        </div>
        <div class="ef-doc-ops">
            @if($canViewDocuments)
                <button class="ib" type="button" title="{{ __('View') }}" aria-label="{{ __('View') }}"
                    data-bs-toggle="modal" data-bs-target="#docViewModal"
                    data-title="{{ $document->title }}"
                    data-name="{{ $document->original_name }}"
                    data-src="{{ route('employees.documents.view', [$employee, $document]) }}"
                    data-kind="{{ $isImage ? 'image' : ($isPdf ? 'pdf' : 'file') }}"
                    data-download="{{ route('employees.documents.download', [$employee, $document]) }}">
                    <x-i name="eye" :size="14" />
                </button>
                <a class="ib" href="{{ route('employees.documents.download', [$employee, $document]) }}" title="{{ __('Download') }}" aria-label="{{ __('Download') }}"><x-i name="dl" :size="14" /></a>
            @endif
            @if($canDeleteDocuments)
                <button class="ib er" type="button" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}" data-doc-delete="{{ route('employees.documents.destroy', [$employee, $document]) }}"><x-i name="trash" :size="14" /></button>
            @endif
        </div>
    </article>
@empty
    <p class="ef-doc-empty">{{ __('No documents uploaded.') }}</p>
@endforelse
