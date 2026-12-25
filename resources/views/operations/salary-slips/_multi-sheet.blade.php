@php
    $showPlainCompany = $showPlainCompany ?? false;
@endphp
<div class="ss-doc ss-doc-multi">
    @if($showPlainCompany && !empty($company))
        <div class="ss-cert-plain-head">
            <div class="ss-cert-company">{{ strtoupper((string) ($company->legal_name ?: $company->name)) }}</div>
            @php
                $addrLine = collect([$company->address, $company->city, $company->state, $company->postal_code])->filter()->implode(', ');
                $contactLine = collect([$company->phone, $company->email, $company->website])->filter()->implode(' | ');
            @endphp
            @if($addrLine !== '')
                <div class="ss-cert-addr">{{ $addrLine }}</div>
            @endif
            @if($contactLine !== '')
                <div class="ss-cert-addr">{{ $contactLine }}</div>
            @endif
        </div>
    @endif

    <div class="ss-cert-date">Date: {{ $slip['issue_date'] }}</div>

    <div class="ss-cert-title"><u>{{ $slip['heading'] }}</u></div>

    <p class="ss-cert-body">
        This is to Certify that <b>{{ $slip['employee']['salutation_name'] }}</b> is working in our firm as a post of
        <b>{{ $slip['employee']['designation'] }}</b> during <b>{{ $slip['duration_text'] }}</b>, the firm has Paid
        Salary by Details as given as below.
    </p>

    <div class="ss-cert-subhead"><u>{{ $slip['section_heading'] }}</u></div>

    <table class="ss-cert-tbl">
        <thead>
        <tr>
            <th style="width:11%">Sr. No.</th>
            <th style="width:27%">Month</th>
            <th style="width:22%">Cheque/Cash</th>
            <th style="width:20%">Pay Date</th>
            <th style="width:20%">Amount</th>
        </tr>
        </thead>
        <tbody>
        @foreach($slip['rows'] as $row)
            <tr>
                <td class="ss-cert-sr">{{ $row['sr'] }}</td>
                <td>{{ $row['month'] }}</td>
                <td>{{ $row['mode'] }}</td>
                <td>{{ $row['pay_date'] }}</td>
                <td>{{ (int) $row['amount'] }}/-</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="ss-cert-sign">Your Faithfully</div>
</div>
