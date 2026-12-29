<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title ?? 'Salary Slip' }}</title>
    <style>
        @page {
            size: letter portrait;
            margin: {{ $letterhead ? '46mm 15mm 37mm 15mm' : '15mm 15mm 15mm 15mm' }};
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: "DejaVu Serif", "Times New Roman", serif;
            color: #111111;
            font-size: 11px;
            line-height: 1.35;
        }
        .ss-letterhead-bg {
            position: fixed;
            top: -46mm;
            left: -15mm;
            width: 215.9mm;
            height: 279.4mm;
            z-index: -10;
        }
        .ss-letterhead-bg img {
            width: 100%;
            height: 100%;
            display: block;
        }
        .ss-page-break {
            page-break-after: always;
        }

        /* Single Month Payslip (Attachment 2 layout) */
        .ss-plain-head {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
            border: 1px solid #111;
        }
        .ss-plain-title {
            text-align: center;
            font-size: 17px;
            font-weight: 700;
            padding: 6px 8px 2px;
        }
        .ss-plain-sub {
            text-align: center;
            font-size: 10px;
            padding: 2px 8px 6px;
            line-height: 1.4;
        }
        .ss-xls {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9.6px;
            color: #111;
            background: transparent;
        }
        .ss-xls td {
            border: 1px solid #111111;
            padding: 4px 7px;
            vertical-align: middle;
        }
        .ss-xls td.c { text-align: center; }
        .ss-xls td.r { text-align: right; }
        .ss-xls-banner {
            text-align: center;
            font-size: 12px;
            font-weight: 700;
            padding: 7px 8px !important;
            background: #f9f9fb;
        }
        .ss-xls-subhead {
            font-weight: 700;
            background: #f3f4f6;
            font-size: 9.8px;
        }
        .ss-xls-th {
            font-weight: 700;
            background: #f3f4f6;
            font-size: 9.8px;
        }
        .ss-xls-nethead {
            text-align: center;
            font-weight: 700;
            font-size: 11px;
            vertical-align: middle !important;
        }
        .ss-xls-netval {
            text-align: center;
            font-weight: 700;
            font-size: 13px;
            padding: 5px 6px !important;
        }
        .ss-xls-days {
            text-align: center;
            font-size: 9.4px;
            font-weight: 600;
        }
        .ss-xls-deptbox {
            text-align: center;
            vertical-align: middle !important;
            color: #444;
            font-size: 9px;
        }
        .ss-bank-box {
            margin-top: 2px;
            line-height: 1.3;
            color: #111;
        }
        .ss-xls-kv {
            font-size: 9.5px;
        }
        .ss-xls-kv .ss-k {
            display: inline-block;
            width: 96px;
        }
        .ss-xls-kv .ss-c {
            display: inline-block;
            width: 10px;
        }
        .ss-xls-kv .ss-code {
            color: #4b5563;
            font-size: 8.6px;
        }
        .ss-xls-bold td {
            font-weight: 700;
        }
        .ss-xls-netbar td {
            font-weight: 700;
            background: #f9f9fb;
            font-size: 10px;
        }
        .ss-xls-words {
            text-align: center;
            font-weight: 700;
            padding: 6px 8px !important;
            font-size: 10px;
        }
        .ss-xls-note {
            text-align: center;
            font-size: 8.6px;
            color: #374151;
            padding: 5px 8px !important;
        }

        /* Multi Month Certificate (Attachment 1 layout) */
        .ss-doc-multi {
            font-family: "DejaVu Serif", "Times New Roman", serif;
            color: #111111;
            padding: 0 4mm;
        }
        .ss-cert-plain-head {
            text-align: center;
            margin-bottom: 14px;
            padding-bottom: 8px;
            border-bottom: 1.5px solid #111;
        }
        .ss-cert-company {
            font-size: 16px;
            font-weight: 700;
        }
        .ss-cert-addr {
            font-size: 9.5px;
            margin-top: 2px;
        }
        .ss-cert-date {
            text-align: right;
            font-weight: 700;
            font-size: 12.5px;
            margin: 4px 0 12px;
        }
        .ss-cert-title {
            text-align: center;
            font-weight: 700;
            font-size: 16px;
            margin: 0 0 14px;
        }
        .ss-cert-body {
            font-size: 12px;
            line-height: 1.55;
            margin: 0 0 16px;
            text-align: left;
        }
        .ss-cert-subhead {
            text-align: center;
            font-weight: 700;
            font-size: 13px;
            margin: 0 0 10px;
        }
        .ss-cert-tbl {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 11px;
            background: transparent;
        }
        .ss-cert-tbl th, .ss-cert-tbl td {
            border: 1px solid #111111;
            padding: 5px 6px;
            text-align: center;
            vertical-align: middle;
        }
        .ss-cert-tbl th {
            font-weight: 700;
            background: #f5f5f7;
        }
        .ss-cert-sr {
            font-weight: 700;
        }
        .ss-cert-sign {
            text-align: right;
            font-weight: 700;
            font-size: 13px;
            margin-top: 38px;
            padding-right: 12px;
        }
    </style>
</head>
<body>
@if($letterhead && !empty($letterheadDataUri))
    <div class="ss-letterhead-bg">
        <img src="{{ $letterheadDataUri }}" alt="">
    </div>
@endif

@foreach($slips as $index => $slip)
    <div class="ss-print-page {{ $index < count($slips) - 1 ? 'ss-page-break' : '' }}">
        @if(($slip['kind'] ?? 'single') === 'multi')
            @include('operations.salary-slips._multi-sheet', [
                'slip' => $slip,
                'showPlainCompany' => ! $letterhead,
                'company' => $company ?? null,
            ])
        @else
            @include('operations.salary-slips._single-sheet', [
                'slip' => $slip,
                'showPlainCompany' => ! $letterhead,
                'company' => $company ?? null,
            ])
        @endif
    </div>
@endforeach
</body>
</html>
