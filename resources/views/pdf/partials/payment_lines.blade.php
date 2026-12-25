@foreach ($payments as $payment)
    <tr class="payment-row">
        <td>{{ $payment['label'] }}@if (!empty($payment['paid_on'])) {{ $payment['paid_on'] }}@endif</td>
        <td class="num">{{ $payment['amount_text'] }}</td>
    </tr>
@endforeach
