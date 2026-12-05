@extends('layouts.app')
@section('title', __('Import employees'))
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('employees.index')" :label="__('Employees')" />
            <h1>{{ __('Import employees') }}</h1>
            <p>{!! __('Download the <a href=":url">template</a>. Codes must already exist for department, category, and status. Invalid rows stop the whole file.', ['url' => route('employees.import.template')]) !!}</p>
        </div>
    </div>
    <form class="card card-body" method="post" action="{{ route('employees.import.store') }}" enctype="multipart/form-data">
        @csrf
        @include('partials.workspace-ids')
        <x-text-field name="file" :label="__('Spreadsheet')" type="file" required />
        <button class="btn btn-primary">{{ __('Import') }}</button>
    </form>
@endsection
