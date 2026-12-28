@if ($variant === 'invoice')
    @php
        $splitSummaryMoney = function (string $amount): array {
            $pos = strrpos($amount, ' ');
            if ($pos === false) {
                return ['', $amount];
            }
            return [substr($amount, 0, $pos), substr($amount, $pos + 1)];
        };
    @endphp
    <table class="summary">
        <tr>
            <td class="label"><div class="cell-label">Subtotal</div></td>
            <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($view['totals']['subtotal_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($view['totals']['subtotal_text'])[1] }}</td></tr></table></div></td>
        </tr>
        @if ($view['totals']['discount'] > 0)
            <tr>
                <td class="label"><div class="cell-label">Diskon</div></td>
                <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($view['totals']['discount_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($view['totals']['discount_text'])[1] }}</td></tr></table></div></td>
            </tr>
        @endif
        @if ($view['totals']['tax'] > 0)
            <tr>
                <td class="label"><div class="cell-label">PPN ({{ $view['totals']['tax_percent'] }}%)</div></td>
                <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($view['totals']['tax_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($view['totals']['tax_text'])[1] }}</td></tr></table></div></td>
            </tr>
        @endif
        <tr class="total-row">
            <td class="label"><div class="cell-label">TOTAL</div></td>
            <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($view['totals']['total_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($view['totals']['total_text'])[1] }}</td></tr></table></div></td>
        </tr>
        @foreach ($view['payments'] as $payment)
            <tr class="payment-row">
                <td class="label"><div class="cell-label">{{ $payment['label'] }}@if (!empty($payment['paid_on'])) {{ $payment['paid_on'] }}@endif</div></td>
                <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($payment['amount_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($payment['amount_text'])[1] }}</td></tr></table></div></td>
            </tr>
        @endforeach
        <tr class="remaining-row">
            <td class="label"><div class="cell-label">SISA TAGIHAN</div></td>
            <td class="amount"><div class="cell-amount"><table class="amt"><tr><td class="cur">{{ $splitSummaryMoney($view['payment_summary']['remaining_text'])[0] }}</td><td class="val">{{ $splitSummaryMoney($view['payment_summary']['remaining_text'])[1] }}</td></tr></table></div></td>
        </tr>
    </table>
@else
    <div class="quote-total-rule"></div>
    <table class="quote-summary">
        @if ($view['totals']['discount'] > 0)
            <tr class="sub-row">
                <td class="label">Subtotal</td>
                <td class="amount">{{ $view['totals']['subtotal_text'] }}</td>
            </tr>
            <tr class="sub-row">
                <td class="label">Diskon</td>
                <td class="amount">{{ $view['totals']['discount_text'] }}</td>
            </tr>
        @endif
        @if ($view['totals']['tax'] > 0)
            <tr class="sub-row">
                <td class="label">PPN ({{ $view['totals']['tax_percent'] }}%)</td>
                <td class="amount">{{ $view['totals']['tax_text'] }}</td>
            </tr>
        @endif
        <tr class="total-row">
            <td class="label">Total</td>
            <td class="amount">{{ $view['totals']['total_text'] }}</td>
        </tr>
    </table>
@endif
