<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $view['title'] }} {{ $view['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.partials.styles')
        .head-grid {
            margin-bottom: 4pt;
        }
        .head-grid > tbody > tr > td {
            vertical-align: top;
        }
        .head-left {
            width: 58%;
        }
        .head-right {
            width: 42%;
        }
    </style>
</head>
<body>
@include('pdf.partials.watermark')

@include('pdf.partials.kop', ['variant' => 'invoice'])

<table class="head-grid">
    <tr>
        <td class="head-left">
            @include('pdf.partials.party', ['variant' => 'invoice'])
        </td>
        <td class="head-right">
            <div class="doc-title">{{ $view['title'] }}</div>
            <table class="meta">
                <tr>
                    <td>Tanggal</td>
                    <td>:</td>
                    <td>{{ $view['document']['issued_on'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td>No. Dokumen</td>
                    <td>:</td>
                    <td>{{ $view['document']['number'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td>Jatuh tempo</td>
                    <td>:</td>
                    <td>{{ $view['document']['due_on'] ?? '-' }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table class="subject-table">
    <tr>
        <td class="label">Perihal</td>
        <td>:</td>
        <td>{{ $view['document']['subject'] ?? '-' }}</td>
    </tr>
    <tr>
        <td class="label">Lokasi pekerjaan</td>
        <td>:</td>
        <td>{{ $view['document']['job_location'] ?? '-' }}</td>
    </tr>
</table>

@include('pdf.partials.items', ['variant' => 'invoice'])

@include('pdf.partials.totals', ['variant' => 'invoice'])

<table class="bottom-grid">
    <tr>
        <td class="bottom-left">
            <div class="terbilang">Terbilang (total) : {{ $view['totals']['terbilang'] }}</div>

            <div class="bank-info">
                <table>
                    <tr>
                        <td>{{ \App\Services\Documents\DocumentLabels::ACCOUNT_NAME }}</td>
                        <td>:</td>
                        <td>{{ $view['bank']['account_name'] ?? '-' }}</td>
                    </tr>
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
                </table>
                <div class="small">Mohon cantumkan nomor dokumen pada berita transfer.</div>
            </div>

            @if (!empty($view['document']['payment_terms']))
                <div class="terms">Syarat : {!! nl2br(e($view['document']['payment_terms'])) !!}</div>
            @endif
            @if (!empty($view['document']['warranty']))
                <div class="terms">{!! nl2br(e($view['document']['warranty'])) !!}</div>
            @endif
            @if (!empty($view['document']['notes']))
                <div class="terms">{!! nl2br(e($view['document']['notes'])) !!}</div>
            @endif
        </td>
        <td class="bottom-right">
            @include('pdf.partials.signature', ['variant' => 'invoice'])
        </td>
    </tr>
</table>

@include('pdf.partials.footer')
</body>
</html>
