<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $view['title'] }} {{ $view['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.partials.styles')
    </style>
</head>
<body>
<div class="receipt-sheet">
    @include('pdf.partials.watermark')

    <table class="receipt-head">
        <tr>
            <td class="receipt-kop">
                @include('pdf.partials.kop', ['variant' => 'receipt'])
            </td>
            <td class="receipt-bank">
                <table>
                    <tr>
                        <td>{{ \App\Services\Documents\DocumentLabels::BANK }}</td>
                        <td>:</td>
                        <td>{{ $view['bank']['bank'] ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td>{{ \App\Services\Documents\DocumentLabels::ACCOUNT_NUMBER }}</td>
                        <td>:</td>
                        <td>{{ $view['bank']['number'] ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td>a.n.</td>
                        <td>:</td>
                        <td>{{ $view['bank']['account_name'] ?? '-' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="receipt-title">{{ $view['title'] }}</div>
    <div class="receipt-no">NO. {{ $view['document']['number'] ?? '-' }}</div>

    <table class="receipt-body">
        <tr>
            <td class="rlabel">Sudah terima dari</td>
            <td class="rcolon">:</td>
            <td>{{ $view['receipt']['received_from'] ?? '-' }}</td>
        </tr>
        <tr>
            <td class="rlabel">Banyaknya uang</td>
            <td class="rcolon">:</td>
            <td>{{ $view['receipt']['terbilang'] }}</td>
        </tr>
        <tr>
            <td class="rlabel">Untuk Pembayaran</td>
            <td class="rcolon">:</td>
            <td>
                @if (!empty($view['receipt']['purpose_lines']))
                    <ul class="receipt-list">
                        @foreach ($view['receipt']['purpose_lines'] as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                @endif
                @foreach ($view['receipt']['detail_lines'] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if (!empty($view['receipt']['invoice_number']))
                    <div>Referensi Invoice : {{ $view['receipt']['invoice_number'] }}</div>
                @endif
                @if (!empty($view['receipt']['method_text']))
                    <div>Metode Pembayaran : {{ $view['receipt']['method_text'] }}</div>
                @endif
            </td>
        </tr>
        <tr class="receipt-amount">
            <td class="rlabel">Jumlah</td>
            <td class="rcolon">:</td>
            <td>{{ $view['receipt']['amount_text'] }}</td>
        </tr>
    </table>

    @if (!empty($view['receipt']['note']))
        <div class="receipt-note">Note : {!! nl2br(e($view['receipt']['note'])) !!}</div>
    @endif

    @if (!empty($view['receipt']['stamp_note']))
        <div class="receipt-stamp-note">{{ $view['receipt']['stamp_note'] }}</div>
    @endif

    <table class="receipt-foot">
        <tr>
            <td></td>
            <td class="receipt-sign">
                @include('pdf.partials.signature', ['variant' => 'receipt'])
            </td>
        </tr>
    </table>

    @include('pdf.partials.footer')
</div>
</body>
</html>
