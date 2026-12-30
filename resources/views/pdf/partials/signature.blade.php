@php
    $profile = $view['profile'];
    $hasAssets = !empty($assets['stamp']) || !empty($assets['signature']);
@endphp
@if ($variant === 'quote')
    <table class="quote-signatures">
        <tr>
            <td class="sig-left">
                <div>Disetujui oleh,</div>
                <div class="signature-area"></div>
                <div class="client-line">( ................................ )</div>
                <div class="client-date">tanggal : ....................</div>
            </td>
            <td class="sig-gap"></td>
            <td class="sig-right">
                <div>Hormat kami,</div>
                <div class="signature-area">
                    @if (!empty($assets['stamp']))
                        <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
                    @endif
                    @if (!empty($assets['signature']))
                        <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
                    @endif
                    @if (!$hasAssets)
                        <div class="signature-placeholder">[ stempel dan tanda tangan ]</div>
                    @endif
                </div>
                <div class="signature-name">( {{ $profile['name'] }} )</div>
            </td>
        </tr>
    </table>
@elseif ($variant === 'receipt')
    <div class="receipt-sign-date">{{ $view['place'] }}, {{ $view['receipt']['date_text'] ?? '-' }}</div>
    <div class="signature-area">
        @if (!empty($assets['signature']))
            <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
        @endif
        @if (!empty($assets['stamp']))
            <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
        @endif
        @if (!$hasAssets)
            <div class="signature-placeholder">[ stempel dan tanda tangan ]</div>
        @endif
    </div>
    <div class="receipt-sign-name">
        ( {{ $profile['name'] }}@if (!empty($profile['phone'])) / {{ $profile['phone'] }}@endif )
    </div>
@else
    <div class="signature-block">
        <div class="signature-company">{{ $profile['name'] }}</div>
        <div class="signature-area">
            @if (!empty($assets['stamp']))
                <img class="stamp" src="{{ $assets['stamp'] }}" alt="Stempel">
            @endif
            @if (!empty($assets['signature']))
                <img class="signature" src="{{ $assets['signature'] }}" alt="Tanda tangan">
            @endif
            @if (!$hasAssets)
                <div class="signature-placeholder">[ stempel dan tanda tangan ]</div>
            @endif
        </div>
        <div class="signature-name">( {{ $profile['name'] }} )</div>
    </div>
@endif
