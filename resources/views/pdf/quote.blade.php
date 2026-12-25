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
@include('pdf.partials.watermark')

@include('pdf.partials.kop', ['variant' => 'quote'])

<div class="quote-place-date">{{ $view['place'] }}, {{ $view['document']['issued_on'] ?? '-' }}</div>

<table class="quote-meta">
    <tr>
        <td>Nomor</td>
        <td>:</td>
        <td>{{ $view['document']['number'] ?? '-' }}</td>
    </tr>
    <tr>
        <td>Lampiran</td>
        <td>:</td>
        <td>-</td>
    </tr>
    <tr>
        <td>Perihal</td>
        <td>:</td>
        <td>{{ $view['document']['subject'] ?? '-' }}</td>
    </tr>
</table>

<div class="quote-body">
    @include('pdf.partials.party', ['variant' => 'quote'])

    <p>Dengan hormat,</p>
    <p>
        Sehubungan dengan rencana pekerjaan {{ $view['document']['job_location'] ?? ($view['document']['subject'] ?? '-') }},
        bersama ini kami sampaikan penawaran biaya beserta perlengkapannya sebagai berikut:
    </p>

    @include('pdf.partials.items', ['variant' => 'quote'])

    @include('pdf.partials.totals', ['variant' => 'quote'])

    <div class="terbilang">Terbilang : {{ $view['totals']['terbilang'] }}</div>

    <div class="terms-title">Ketentuan penawaran :</div>
    <ol class="terms-list">
        @if (!empty($view['document']['valid_until']))
            <li>Penawaran berlaku sampai tanggal {{ $view['document']['valid_until'] }}.</li>
        @endif
        @if (!empty($view['document']['estimated_days']))
            <li>Estimasi pengerjaan {{ $view['document']['estimated_days'] }}.</li>
        @endif
        @if (!empty($view['document']['payment_terms']))
            <li>Pembayaran: {!! nl2br(e($view['document']['payment_terms'])) !!}</li>
        @endif
        @if (!empty($view['document']['warranty']))
            <li>Garansi: {!! nl2br(e($view['document']['warranty'])) !!}</li>
        @endif
        @if (!empty($view['document']['notes']))
            <li>Catatan: {!! nl2br(e($view['document']['notes'])) !!}</li>
        @endif
    </ol>

    <p>Demikian penawaran kami, atas perhatiannya kami ucapkan terima kasih.</p>

    @include('pdf.partials.signature', ['variant' => 'quote'])
</div>

@include('pdf.partials.footer')
</body>
</html>
