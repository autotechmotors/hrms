@php
    $showPlainCompany = $showPlainCompany ?? false;
    $emp = $slip['employee'];
    $per = $slip['period'];
    $earn = $slip['earnings'];
    $ded = $slip['deductions'];
    $reimb = $slip['reimbursements'];
    $pay = $slip['payment'];
    $rsMoney = fn (int|float $v): string => '&#8377;' . number_format((float) $v, 2);
@endphp
<div class="ss-doc ss-doc-single">
    @if($showPlainCompany && !empty($company))
        <table class="ss-plain-head">
            <tr>
                <td class="ss-plain-title">{{ strtoupper((string) ($company->legal_name ?: $company->name)) }}</td>
            </tr>
            @php
                $addrLine = collect([$company->address, $company->city, $company->state, $company->postal_code])->filter()->implode(', ');
                $contactLine = collect([$company->phone ? 'Mo: '.$company->phone : null, $company->email, $company->website])->filter()->implode(' · ');
            @endphp
            @if($addrLine !== '' || $contactLine !== '')
                <tr>
                    <td class="ss-plain-sub">{{ $addrLine }}@if($addrLine !== '' && $contactLine !== '')<br>@endif{{ $contactLine }}</td>
                </tr>
            @endif
        </table>
    @endif

    <table class="ss-xls">
        <colgroup>
            <col style="width:29%">
            <col style="width:15%">
            <col style="width:7%">
            <col style="width:23%">
            <col style="width:16%">
            <col style="width:10%">
        </colgroup>
        <tr>
            <td colspan="6" class="ss-xls-banner">Payslip for the Month of &nbsp; {{ $per['label'] }}</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-subhead">Employee Pay Summary</td>
            <td colspan="3" rowspan="3" class="ss-xls-nethead">Employee Net Pay</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">Employee Name</span><span class="ss-c">:</span> {{ $emp['name'] }} <span class="ss-code">({{ $emp['code'] }})</span></td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">Designation</span><span class="ss-c">:</span> {{ $emp['designation'] }}</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">Date of Joining</span><span class="ss-c">:</span> {{ $emp['joining_short'] }}</td>
            <td colspan="3" class="ss-xls-netval">Rs. {{ number_format((int) $slip['net_payable']) }}/-</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">Pay Period</span><span class="ss-c">:</span> {{ $per['label'] }}</td>
            <td colspan="3" class="ss-xls-days">Paid Days: {{ $per['paid_days'] }} | LOP Days: {{ $per['lop_days'] }}</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">Pay Date</span><span class="ss-c">:</span> {{ $per['pay_date'] }}</td>
            <td colspan="3" rowspan="3" class="ss-xls-deptbox">
                @if($emp['department'] !== '—')
                    <span class="ss-dept-tag">Department: {{ $emp['department'] }}</span>
                @endif
                @if(! empty($pay['show_bank']))
                    <div class="ss-bank-box">
                        @if($pay['has_bank'])
                            <div>Bank: {{ $pay['bank_name'] ?: '—' }}</div>
                            <div>A/C No: {{ $pay['account_number'] }}</div>
                            @if(filled($pay['ifsc']))
                                <div>IFSC: {{ $pay['ifsc'] }}</div>
                            @endif
                        @else
                            <div>Bank: Not available</div>
                        @endif
                    </div>
                @endif
            </td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">PF A/C Number</span><span class="ss-c">:</span> {{ $emp['pf_number'] }}</td>
        </tr>
        <tr>
            <td colspan="3" class="ss-xls-kv"><span class="ss-k">UAN Number</span><span class="ss-c">:</span> {{ $emp['uan_number'] }}</td>
        </tr>

        <tr>
            <td class="ss-xls-th">EARNINGS</td>
            <td colspan="2" class="ss-xls-th c">AMOUNT</td>
            <td class="ss-xls-th">DEDUCTIONS</td>
            <td colspan="2" class="ss-xls-th c">AMOUNT</td>
        </tr>
        <tr>
            <td>Basic Salary</td>
            <td colspan="2" class="c">{!! $rsMoney($earn['basic']) !!}</td>
            <td>PF</td>
            <td colspan="2" class="c">{!! $rsMoney($ded['pf']) !!}</td>
        </tr>
        <tr>
            <td>Allowances</td>
            <td colspan="2" class="c">{!! $rsMoney($earn['allowances']) !!}</td>
            <td>TDS</td>
            <td colspan="2" class="c">{!! $rsMoney($ded['tds']) !!}</td>
        </tr>
        <tr>
            <td>Other Benefits</td>
            <td colspan="2" class="c">{!! $rsMoney($earn['other_benefits']) !!}</td>
            @if(($ded['advance'] ?? 0) > 0)
                <td>Advance</td>
                <td colspan="2" class="c">{!! $rsMoney($ded['advance']) !!}</td>
            </tr>
            <tr>
                <td>&nbsp;</td>
                <td colspan="2" class="c">&nbsp;</td>
            @endif
            <td>Other Deduction</td>
            <td colspan="2" class="c">{!! $rsMoney($ded['other']) !!}</td>
        </tr>
        <tr class="ss-xls-bold">
            <td>Gross Earnings</td>
            <td colspan="2" class="c">{!! $rsMoney($earn['gross']) !!}</td>
            <td>Total Deductions</td>
            <td colspan="2" class="c">{!! $rsMoney($ded['total']) !!}</td>
        </tr>

        <tr>
            <td colspan="3" class="ss-xls-subhead">REIMBURSEMENTS</td>
            <td colspan="3" class="ss-xls-subhead">PAYMENT DETAILS</td>
        </tr>
        <tr>
            <td>Reimbursement 1</td>
            <td colspan="2" class="c">{!! $rsMoney($reimb['r1']) !!}</td>
            <td>Bank</td>
            <td colspan="2" class="r">{{ number_format((int) $pay['bank']) }}</td>
        </tr>
        <tr>
            <td>Reimbursement 2</td>
            <td colspan="2" class="c">{!! $rsMoney($reimb['r2']) !!}</td>
            <td>Cash</td>
            <td colspan="2" class="r">{{ number_format((int) $pay['cash']) }}</td>
        </tr>
        <tr class="ss-xls-bold">
            <td>Total Reimbursements</td>
            <td colspan="2" class="c">{!! $rsMoney($reimb['total']) !!}</td>
            <td colspan="3">@if(! empty($ded['advance_left']))Advance Balance Left: {!! $rsMoney($ded['advance_left']) !!}@else Payment Mode: {{ $pay['mode'] }}@endif</td>
        </tr>

        <tr class="ss-xls-netbar">
            <td colspan="4">NETPAY</td>
            <td colspan="2" class="r">AMOUNT RS. {{ number_format((int) $slip['net_payable']) }}/-</td>
        </tr>
        <tr>
            <td colspan="4">Gross Earnings</td>
            <td colspan="2" class="r">{!! $rsMoney($earn['gross']) !!}</td>
        </tr>
        <tr>
            <td colspan="4">Total Deductions</td>
            <td colspan="2" class="r">{!! $rsMoney($ded['total']) !!}</td>
        </tr>
        <tr>
            <td colspan="4">Total Reimbursements</td>
            <td colspan="2" class="r">{!! $rsMoney($reimb['total']) !!}</td>
        </tr>
        <tr class="ss-xls-bold">
            <td colspan="4" class="r">Total Net Payable</td>
            <td colspan="2" class="r">{!! $rsMoney($slip['net_payable']) !!}</td>
        </tr>
        <tr>
            <td colspan="6" class="ss-xls-words">Total Net Payable - {{ $slip['net_words'] }}</td>
        </tr>
        <tr>
            <td colspan="6" class="ss-xls-note">**Total Net Payable = Gross Earnings - Total Deductions + Total Reimbursements</td>
        </tr>
    </table>
</div>
