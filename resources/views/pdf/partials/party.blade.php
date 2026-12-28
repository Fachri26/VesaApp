@php
    $client = $view['document']['client'];
    $contact = $view['document']['contact'];
@endphp
@if ($variant === 'quote')
    <div class="quote-party">
        <div>Kepada Yth.</div>
        <div class="party-name">{{ $client['name'] ?? '-' }}</div>
        <div>Up. {{ $contact['name'] ?? '-' }}</div>
        <div>di {{ $client['address'] ?? $view['place'] }}</div>
    </div>
@else
    <div class="invoice-party">
        <div>Kepada :</div>
        <div class="party-name">{{ $client['name'] ?? '-' }}</div>
        <div>Up. {{ $contact['name'] ?? '-' }}</div>
        @if (!empty($client['address']))
            <div>{{ $client['address'] }}</div>
        @endif
        @if (!empty($contact['phone']))
            <div>Telp : {{ $contact['phone'] }}</div>
        @endif
    </div>
@endif
