@if ($variant === 'invoice')
    <table class="summary">
        <tr>
            <td>Subtotal</td>
            <td class="num">{{ $view['totals']['subtotal_text'] }}</td>
        </tr>
        @if ($view['totals']['discount'] > 0)
            <tr>
                <td>Diskon</td>
                <td class="num">{{ $view['totals']['discount_text'] }}</td>
            </tr>
        @endif
        @if ($view['totals']['tax'] > 0)
            <tr>
                <td>PPN ({{ $view['totals']['tax_percent'] }}%)</td>
                <td class="num">{{ $view['totals']['tax_text'] }}</td>
            </tr>
        @endif
        <tr class="total-row">
            <td>TOTAL</td>
            <td class="num">{{ $view['totals']['total_text'] }}</td>
        </tr>
        @include('pdf.partials.payment_lines', ['payments' => $view['payments']])
        <tr class="remaining-row">
            <td>SISA TAGIHAN</td>
            <td class="num">{{ $view['payment_summary']['remaining_text'] }}</td>
        </tr>
    </table>
@else
    <table class="summary quote-summary">
        @if ($view['totals']['discount'] > 0)
            <tr>
                <td>Subtotal</td>
                <td class="num">{{ $view['totals']['subtotal_text'] }}</td>
            </tr>
            <tr>
                <td>Diskon</td>
                <td class="num">{{ $view['totals']['discount_text'] }}</td>
            </tr>
        @endif
        <tr class="total-row">
            <td>Total</td>
            <td class="num">{{ $view['totals']['total_text'] }}</td>
        </tr>
    </table>
@endif
