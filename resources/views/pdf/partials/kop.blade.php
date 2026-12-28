@php
    $profile = $view['profile'];
@endphp
@if ($variant === 'quote')
    <div class="quote-head">
        @if (!empty($assets['logo']))
            <div class="company-logo"><img src="{{ $assets['logo'] }}" alt="Logo"></div>
        @endif
        <div class="quote-company-name">{{ $profile['name'] }}</div>
        <div class="quote-company-line">
            {{ $profile['address'] ?? '-' }}@if (!empty($profile['phone'])) <span class="dj-dot">&middot;</span> Telp. {{ $profile['phone'] }}@endif @if (!empty($profile['email'])) <span class="dj-dot">&middot;</span> {{ $profile['email'] }}@endif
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
                @if ($variant === 'receipt')
                    <div class="kop-line">
                        {{ $profile['address'] ?? '-' }}@if (!empty($profile['phone'])) <span class="dj-dot">&middot;</span> Telp. {{ $profile['phone'] }}@endif @if (!empty($profile['email'])) <span class="dj-dot">&middot;</span> {{ $profile['email'] }}@endif
                    </div>
                @else
                    <div class="kop-line company-line first">{{ $profile['address'] ?? '-' }}</div>
                    @if (!empty($profile['phone']))
                        <div class="kop-line company-line">Telp : {{ $profile['phone'] }}</div>
                    @endif
                    @if (!empty($profile['email']))
                        <div class="kop-line company-line">Email : {{ $profile['email'] }}</div>
                    @endif
                @endif
            </td>
        </tr>
    </table>
@endif
