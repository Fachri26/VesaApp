@php
    $client = $view['document']['client'];
    $contact = $view['document']['contact'];
@endphp
@if ($variant === 'quote')
    <div class="party">
        <div>Kepada Yth.</div>
        <div><strong>{{ $client['name'] ?? '-' }}</strong></div>
        <div>Up. {{ $contact['name'] ?? '-' }}</div>
        <div>di {{ $client['address'] ?? $view['place'] }}</div>
    </div>
@else
    <table class="party">
        <tr>
            <td class="party-label">Kepada</td>
            <td class="party-colon">:</td>
            <td><strong>{{ $client['name'] ?? '-' }}</strong></td>
        </tr>
        <tr>
            <td></td>
            <td></td>
            <td>Up. {{ $contact['name'] ?? '-' }}</td>
        </tr>
        @if (!empty($client['address']))
            <tr>
                <td></td>
                <td></td>
                <td>{{ $client['address'] }}</td>
            </tr>
        @endif
        @if (!empty($contact['phone']))
            <tr>
                <td></td>
                <td></td>
                <td>Telp : {{ $contact['phone'] }}</td>
            </tr>
        @endif
    </table>
@endif
