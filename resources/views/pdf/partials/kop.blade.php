@php
    $profile = $view['profile'];
@endphp
@if ($variant === 'quote')
    <div class="kop-center">
        @if (!empty($assets['logo']))
            <div><img src="{{ $assets['logo'] }}" alt="Logo" style="max-height: 44pt;"></div>
        @endif
        <div class="kop-name">{{ $profile['name'] }}</div>
        <div class="kop-line">{{ $profile['address'] ?? '-' }}</div>
        <div class="kop-line">
            @if (!empty($profile['phone']))Telp. {{ $profile['phone'] }}@endif
            @if (!empty($profile['phone']) && !empty($profile['email'])) &middot; @endif
            @if (!empty($profile['email'])){{ $profile['email'] }}@endif
        </div>
    </div>
@else
    <table class="kop">
        <tr>
            @if (!empty($assets['logo']))
                <td class="kop-logo-cell"><img src="{{ $assets['logo'] }}" alt="Logo"></td>
            @endif
            <td>
                <div class="kop-name">{{ $profile['name'] }}</div>
                <div class="kop-line">{{ $profile['address'] ?? '-' }}</div>
                @if (!empty($profile['phone']))
                    <div class="kop-line">Telp : {{ $profile['phone'] }}</div>
                @endif
                @if (!empty($profile['email']))
                    <div class="kop-line">Email : {{ $profile['email'] }}</div>
                @endif
            </td>
        </tr>
    </table>
@endif
