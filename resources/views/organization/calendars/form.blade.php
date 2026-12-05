@extends('layouts.app')
@section('title', $calendar ? __('Edit work calendar') : __('New work calendar'))
@section('content')
    @php $days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday']; @endphp
    <div class="ph">
        <div>
            <x-back :href="route('work-calendars.index')" :label="__('Work calendars')" />
            <h1>{{ $calendar ? __('Edit work calendar') : __('New work calendar') }}</h1>
        </div>
    </div>
    <form class="card card-body org-form" method="post" action="{{ $calendar ? route('work-calendars.update', $calendar) : route('work-calendars.store') }}">
        @csrf @if($calendar) @method('put') @endif
        @include('partials.workspace-ids', ['companyId' => $calendar->company_id ?? null])
        <x-text-field name="name" :label="__('Name')" :value="$calendar->name ?? ''" required />
        <x-text-field name="effective_from" :label="__('Effective from')" type="date" :value="optional($calendar?->effective_from)->toDateString()" required />
        <x-text-field name="effective_to" :label="__('Effective to')" type="date" :value="optional($calendar?->effective_to)->toDateString()" />
        <div class="mb-3">
            <div class="form-label">Working days</div>
            @foreach($days as $number => $label)
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="checkbox" name="working_days[]" value="{{ $number }}" id="day{{ $number }}" @checked(in_array($number, old('working_days', $workingDays), true))>
                    <label class="form-check-label" for="day{{ $number }}">{{ $label }}</label>
                </div>
            @endforeach
            @error('working_days')<div class="text-danger small">{{ $message }}</div>@enderror
        </div>
        <x-check-field name="is_active" :label="__('Active')" :checked="$calendar->is_active ?? true" />
        <div class="org-form-actions">
            <a class="btn" href="{{ route('work-calendars.index') }}">{{ __('Cancel') }}</a>
            <button class="btn pr" type="submit">Save calendar</button>
        </div>
    </form>
@endsection
