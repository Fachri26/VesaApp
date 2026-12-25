@php
    $profile = $view['profile'];
@endphp
@if ($variant === 'quote')
    <table class="quote-signatures signature-table">
        <tr>
            <td>
                <div>Hormat kami,</div>
                <div class="signature-company">{{ $profile['name'] }}</div>
                <div class="signature-area">
                    @if (!empty($assets['stamp']))
                        <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
                    @endif
                    @if (!empty($assets['signature']))
                        <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
                    @endif
                </div>
                <div class="signature-name">( {{ $profile['name'] }} )</div>
            </td>
            <td>
                <div>Disetujui oleh,</div>
                <div class="signature-empty-line">( ................................ )</div>
                <div class="signature-name" style="margin-top: 4pt;">tanggal : ....................</div>
            </td>
        </tr>
    </table>
@elseif ($variant === 'receipt')
    <div>{{ $view['place'] }}, {{ $view['receipt']['date_text'] ?? '-' }}</div>
    <div class="signature-area">
        @if (!empty($assets['stamp']))
            <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
        @endif
        @if (!empty($assets['signature']))
            <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
        @endif
    </div>
    <div class="signature-name">
        ( {{ $profile['name'] }}@if (!empty($profile['phone'])) / {{ $profile['phone'] }}@endif )
    </div>
@else
    <div class="signature-company">{{ $profile['name'] }}</div>
    <div class="signature-area">
        @if (!empty($assets['stamp']))
            <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
        @endif
        @if (!empty($assets['signature']))
            <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
        @endif
    </div>
    <div class="signature-name">( {{ $profile['name'] }} )</div>
@endif
