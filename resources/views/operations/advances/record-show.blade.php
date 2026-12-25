@extends('layouts.app')
@section('title', $employee->full_name)
@section('content')
    @php $money = fn ($value) => '₹'.number_format((float) $value, 2); @endphp
    <div class="ph">
        <div>
            <x-back :href="route('advances.records')" :label="__('Advance records')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }}@if($employee->department) · {{ $employee->department->name }}@endif</p>
        </div>
    </div>

    <div class="ar-stats g c4">
        <div class="card kp">
            <small>{{ __('Salary') }}</small>
            <b>{{ $basis['label'] }}</b>
            <span>{{ $basis['kind'] === 'piece' ? __('Latest sheet net') : __('Hours based monthly salary') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Times taken') }}</small>
            <b>{{ $history['taken'] }}</b>
            <span>{{ __('Advance requests on this person') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Recovered') }}</small>
            <b>{{ $money($history['recovered']) }}</b>
            <span>{{ __('Already deducted') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Remaining') }}</small>
            <b>{{ $money($history['outstanding']) }}</b>
            <span>{{ __('Still to deduct') }}</span>
        </div>
    </div>

    @if($months->isNotEmpty())
        <div class="ar-months">
            @foreach($months as $month)
                <article class="card ar-month">
                    <small>{{ $month['month'] ? \Carbon\Carbon::createFromFormat('Y-m', $month['month'])->format('M Y') : '—' }}</small>
                    <b>{{ $money($month['amount']) }}</b>
                    <span>{{ __('Deducted this month') }}</span>
                </article>
            @endforeach
        </div>
    @endif

    <section class="card ar-detail">
        <header>
            <div>
                <h3>{{ __('Advance history') }}</h3>
                <p>{{ __('Each request, the day it was created, and the day it was approved.') }}</p>
            </div>
        </header>
        <div class="tw">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Title') }}</th>
                        <th class="ad-money">{{ __('Amount') }}</th>
                        <th class="ad-money">{{ __('Remaining') }}</th>
                        <th>{{ __('Created') }}</th>
                        <th>{{ __('Approved') }}</th>
                        <th>{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($advances as $advance)
                    @php
                        $over = \App\Support\AdvancePayBasis::exceeds($basis['salary'], (float) $advance->amount);
                    @endphp
                    <tr>
                        <td>
                            {{ $advance->title }}
                            @if($over)
                                <small class="ad-over-inline">{{ __('More than salary') }}</small>
                            @endif
                            @if($advance->status === 'rejected' && $advance->decision_note)
                                <small class="ad-reason-inline">{{ __('Reason') }}: {{ $advance->decision_note }}</small>
                            @endif
                            @foreach($advance->recoveries->where('status', 'posted') as $recovery)
                                <small class="ar-deduct">
                                    {{ $recovery->sheet?->ends_on?->format('M Y') ?? $recovery->posted_at?->format('M Y') }}
                                    · {{ $money($recovery->amount) }}
                                    · {{ __('left') }} {{ $money($recovery->closing_balance) }}
                                </small>
                            @endforeach
                        </td>
                        <td class="ad-money">{{ $money($advance->amount) }}</td>
                        <td class="ad-money">{{ $money($advance->balance) }}</td>
                        <td>{{ $advance->created_at?->format('d M Y') }}</td>
                        <td>{{ $advance->decided_at && in_array($advance->status, ['active', 'completed', 'closed'], true) ? $advance->decided_at->format('d M Y') : '—' }}</td>
                        <td>{{ ucfirst($advance->status === 'active' ? 'approved' : $advance->status) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="ad-empty">{{ __('No advances on this person.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
