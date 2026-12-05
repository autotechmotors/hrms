@extends('layouts.app')
@section('title', $field ? __('Edit custom field') : __('New custom field'))
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('custom-fields.index')" :label="__('Custom fields')" />
            <h1>{{ $field ? __('Edit custom field') : __('New custom field') }}</h1>
        </div>
    </div>
    <form class="card card-body org-form" method="post" action="{{ $field ? route('custom-fields.update', $field) : route('custom-fields.store') }}">
        @csrf @if($field) @method('put') @endif
        @include('partials.workspace-ids', ['companyId' => $field->company_id ?? null])
        <x-text-field name="name" :label="__('Name')" :value="$field->name ?? ''" required />
        <x-text-field name="code" :label="__('Code')" :value="$field->code ?? ''" required />
        <x-select-field name="field_type" :label="__('Type')" required>
            @foreach(['text','number','date','textarea','select'] as $type)
                <option value="{{ $type }}" @selected(old('field_type', $field->field_type ?? 'text') === $type)>{{ ucfirst($type) }}</option>
            @endforeach
        </x-select-field>
        <x-text-field name="options" :label="__('Select options, comma separated')" :value="$field ? implode(', ', $field->options ?? []) : ''" />
        <x-text-field name="sort_order" :label="__('Sort order')" type="number" :value="$field->sort_order ?? 0" />
        <x-check-field name="is_required" :label="__('Required')" :checked="$field->is_required ?? false" />
        <x-check-field name="is_active" :label="__('Active')" :checked="$field->is_active ?? true" />
        <div class="org-form-actions">
            <a class="btn" href="{{ route('custom-fields.index') }}">{{ __('Cancel') }}</a>
            <button class="btn pr" type="submit">Save field</button>
        </div>
    </form>
@endsection
