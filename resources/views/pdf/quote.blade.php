<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $view['title'] }} {{ $view['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.partials.styles')
    </style>
</head>
<body class="doc-quote">
@include('pdf.partials.watermark')

@include('pdf.partials.kop', ['variant' => 'quote'])

@include('pdf.partials.rule', ['class' => 'quote-rule'])

<div class="quote-date">{{ $view['place'] }}, {{ $view['document']['issued_on'] ?? '-' }}</div>

<table class="quote-meta">
    <tr>
        <td class="label">Nomor</td>
        <td class="colon">:</td>
        <td class="value">{{ $view['document']['number'] ?? '-' }}</td>
    </tr>
    <tr>
        <td class="label">Lampiran</td>
        <td class="colon">:</td>
        <td class="value">-</td>
    </tr>
    <tr>
        <td class="label">Perihal</td>
        <td class="colon">:</td>
        <td class="value bold">{{ $view['document']['subject'] ?? '-' }}</td>
    </tr>
</table>

@include('pdf.partials.party', ['variant' => 'quote'])

<div class="quote-greeting">Dengan hormat,</div>
<div class="quote-intro">
    Sehubungan dengan rencana pekerjaan {{ $view['document']['job_location'] ?? ($view['document']['subject'] ?? '-') }},
    bersama ini kami sampaikan penawaran biaya beserta perlengkapannya sebagai berikut:
</div>

@include('pdf.partials.items', ['variant' => 'quote'])

@include('pdf.partials.totals', ['variant' => 'quote'])

<div class="terbilang">Terbilang : {{ $view['totals']['terbilang'] }}</div>

<div class="terms-title">Ketentuan penawaran :</div>

@php
    $termsLines = [];
    if (!empty($view['document']['valid_until'])) {
        $termsLines[] = 'Penawaran berlaku sampai tanggal '.$view['document']['valid_until'].'.';
    }
    if (!empty($view['document']['estimated_days'])) {
        $termsLines[] = 'Estimasi pengerjaan '.$view['document']['estimated_days'].'.';
    }
    if (!empty($view['document']['payment_terms'])) {
        $termsLines[] = 'Pembayaran: '.$view['document']['payment_terms'];
    }
    if (!empty($view['document']['warranty'])) {
        $termsLines[] = 'Garansi: '.$view['document']['warranty'];
    }
    if (!empty($view['document']['notes'])) {
        $termsLines[] = 'Catatan: '.$view['document']['notes'];
    }
@endphp

<div class="terms-list">
    @foreach ($termsLines as $index => $termLine)
        <div class="terms-item">{{ $index + 1 }}. {!! nl2br(e($termLine)) !!}</div>
    @endforeach
</div>

<div class="quote-closing">Demikian penawaran kami, atas perhatiannya kami ucapkan terima kasih.</div>

@include('pdf.partials.signature', ['variant' => 'quote'])

@include('pdf.partials.footer')
</body>
</html>
