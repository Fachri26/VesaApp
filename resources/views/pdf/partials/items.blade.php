@if ($variant === 'quote')
    <table class="quote-items">
        @forelse ($view['items'] as $item)
            <tr>
                <td class="quote-bullet">&bull;</td>
                <td>{{ $item['quote_description'] }}</td>
                <td class="num quote-price">{{ $item['amount_text'] }}</td>
            </tr>
        @empty
            <tr>
                <td class="quote-bullet">&bull;</td>
                <td>-</td>
                <td class="num quote-price">Rp 0</td>
            </tr>
        @endforelse
    </table>
@else
    <table class="items">
        <thead>
            <tr>
                <th class="col-no center">No.</th>
                <th class="col-desc">Uraian</th>
                <th class="col-qty center">Jml</th>
                <th class="col-price num">Harga satuan</th>
                <th class="col-amount num">Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($view['items'] as $item)
                <tr>
                    <td class="center">{{ $item['number'] }}</td>
                    <td>{{ $item['description'] }}</td>
                    <td class="center">{{ $item['qty_text'] }}</td>
                    <td class="num">{{ $item['unit_price_text'] }}</td>
                    <td class="num">{{ $item['amount_text'] }}</td>
                </tr>
            @empty
                <tr>
                    <td class="center">-</td>
                    <td>-</td>
                    <td class="center">-</td>
                    <td class="num">Rp 0</td>
                    <td class="num">Rp 0</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endif
