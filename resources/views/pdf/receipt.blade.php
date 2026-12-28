<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $view['title'] }} {{ $view['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.partials.styles')
    </style>
</head>
<body class="doc-receipt">
<div class="receipt-sheet">
    @include('pdf.partials.watermark')

    <table class="receipt-head">
        <tr>
            <td class="receipt-kop">
                @include('pdf.partials.kop', ['variant' => 'receipt'])
            </td>
            <td class="receipt-bank">
                <div class="receipt-bank-line">{{ \App\Services\Documents\DocumentLabels::BANK }} : {{ $view['bank']['bank'] ?? '-' }}</div>
                <div class="receipt-bank-line">{{ \App\Services\Documents\DocumentLabels::ACCOUNT_NUMBER }} : {{ $view['bank']['number'] ?? '-' }}</div>
                <div class="receipt-bank-line an-row">a.n. : {{ $view['bank']['account_name'] ?? '-' }}</div>
            </td>
        </tr>
    </table>

    @include('pdf.partials.rule', ['class' => 'receipt-rule'])

    <div class="receipt-title"><span>{{ $view['title'] }}</span></div>
    <div class="receipt-no">NO. {{ $view['document']['number'] ?? '-' }}</div>

    <table class="receipt-fields">
        <tr class="rrow">
            <td class="rlabel">Sudah terima dari</td>
            <td class="rcolon">:</td>
            <td class="rvalue">{{ $view['receipt']['received_from'] ?? '-' }}</td>
        </tr>
        <tr class="rrow">
            <td class="rlabel">Banyaknya uang</td>
            <td class="rcolon">:</td>
            <td class="rvalue terbilang-value">{{ $view['receipt']['terbilang'] }}</td>
        </tr>
        <tr class="receipt-blank">
            <td class="rlabel"></td>
            <td class="rcolon"></td>
            <td class="rvalue"></td>
        </tr>
    </table>

    <div class="receipt-box">
        <div class="receipt-box-title">Untuk Pembayaran :</div>

        @if (!empty($view['receipt']['purpose_lines']))
            <table class="receipt-purpose">
                @foreach ($view['receipt']['purpose_lines'] as $line)
                    <tr>
                        <td class="purpose-text"><span class="dj-dot">&bull;</span> {{ $line }}</td>
                        @if ($loop->first)
                            <td class="purpose-amount">{{ $view['receipt']['amount_text'] }}</td>
                        @else
                            <td class="purpose-amount"></td>
                        @endif
                    </tr>
                @endforeach
            </table>
        @endif

        @foreach ($view['receipt']['detail_lines'] as $line)
            <div class="receipt-detail">{{ $line }}</div>
        @endforeach

        @if (!empty($view['receipt']['invoice_number']))
            <div class="receipt-meta">Referensi Invoice : {{ $view['receipt']['invoice_number'] }}</div>
        @endif
        @if (!empty($view['receipt']['method_text']))
            <div class="receipt-meta">Metode Pembayaran : {{ $view['receipt']['method_text'] }}</div>
        @endif
    </div>

    <table class="receipt-bottom">
        <tr>
            <td class="receipt-bottom-left">
                <table class="receipt-amount-row">
                    <tr>
                        <td class="receipt-amount-label">Jumlah :</td>
                        <td class="receipt-amount-cell">
                            <div class="receipt-amount-box"><span>{{ $view['receipt']['amount_text'] }}</span></div>
                        </td>
                    </tr>
                </table>

                @if (!empty($view['receipt']['note']))
                    <div class="receipt-note">Note : {!! nl2br(e($view['receipt']['note'])) !!}</div>
                @endif
                @if (!empty($view['receipt']['stamp_note']))
                    <div class="receipt-stamp-note">{{ $view['receipt']['stamp_note'] }}</div>
                @endif
            </td>
            <td class="receipt-bottom-right">
                @include('pdf.partials.signature', ['variant' => 'receipt'])
            </td>
        </tr>
    </table>

    @include('pdf.partials.footer')
</div>
</body>
</html>
