@extends('layouts.app')
@section('title', $employee->full_name.' — Hours & pay')
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('hours-pay.index')" :label="__('Hours & pay')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }} · {{ $employee->department?->name ?? 'No department' }}</p>
        </div>
    </div>
    <div class="hp" id="hpDetail">
        @include('operations.hours-pay._detail')
    </div>
@endsection

@push('scripts')
    @include('operations.hours-pay._detail-script')
@endpush
