<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $view['title'] }} {{ $view['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.partials.styles')
    </style>
</head>
<body class="doc-invoice">
@include('pdf.partials.watermark')

<table class="invoice-head">
    <tr>
        <td class="invoice-company">
            @include('pdf.partials.kop', ['variant' => 'invoice'])
        </td>
        <td class="invoice-meta">
            <div class="invoice-title">{{ $view['title'] }}</div>
            <table class="meta">
                <tr>
                    <td class="label">Tanggal</td>
                    <td class="colon">:</td>
                    <td class="value">{{ $view['document']['issued_on'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td class="label">No. Dokumen</td>
                    <td class="colon">:</td>
                    <td class="value bold">{{ $view['document']['number'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td class="label">Jatuh tempo</td>
                    <td class="colon">:</td>
                    <td class="value">{{ $view['document']['due_on'] ?? '-' }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

@include('pdf.partials.rule', ['class' => 'invoice-rule'])

@include('pdf.partials.party', ['variant' => 'invoice'])

<table class="invoice-subject">
    <tr>
        <td class="label">Perihal</td>
        <td class="value">: {{ $view['document']['subject'] ?? '-' }}</td>
    </tr>
    <tr>
        <td class="label">Lokasi pekerjaan</td>
        <td class="value">: {{ $view['document']['job_location'] ?? '-' }}</td>
    </tr>
</table>

@include('pdf.partials.items', ['variant' => 'invoice'])

<table class="invoice-after">
    <tr>
        <td class="invoice-left">
            <div class="terbilang-label">Terbilang (total) :</div>
            <div class="terbilang-value">{{ $view['totals']['terbilang'] }}</div>

            <table class="bank-info">
                <tr>
                    <td class="label">{{ \App\Services\Documents\DocumentLabels::ACCOUNT_NAME }}</td>
                    <td>: {{ $view['bank']['account_name'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td class="label">{{ \App\Services\Documents\DocumentLabels::BANK }}</td>
                    <td>: {{ $view['bank']['bank'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td class="label">{{ \App\Services\Documents\DocumentLabels::ACCOUNT_NUMBER }}</td>
                    <td>: {{ $view['bank']['number'] ?? '-' }}</td>
                </tr>
            </table>

            <div class="invoice-small-note">Mohon cantumkan nomor dokumen pada berita transfer.</div>

            @if (!empty($view['document']['payment_terms']))
                <div class="terms">Syarat : {!! nl2br(e($view['document']['payment_terms'])) !!}</div>
            @endif
            @php
                $warrantyText = trim((string) ($view['document']['warranty'] ?? ''));
                $notesText = trim((string) ($view['document']['notes'] ?? ''));
                if ($warrantyText !== '' && $notesText !== '' && mb_stripos($warrantyText, $notesText) !== false) {
                    $notesText = '';
                }
                $guaranteeText = trim($warrantyText.($warrantyText !== '' && $notesText !== '' ? ' ' : '').$notesText);
            @endphp
            @if ($guaranteeText !== '')
                <div class="terms terms-indent">{!! nl2br(e($guaranteeText)) !!}</div>
            @endif
        </td>
        <td class="invoice-right">
            @include('pdf.partials.totals', ['variant' => 'invoice'])
            @include('pdf.partials.signature', ['variant' => 'invoice'])
        </td>
    </tr>
</table>

@include('pdf.partials.footer')
</body>
</html>
