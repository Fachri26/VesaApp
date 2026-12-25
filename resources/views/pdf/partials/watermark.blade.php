@if (!empty($view['watermark']))
    <div class="watermark">{{ $view['watermark'] }}</div>
@endif
@if (!empty($view['paid']))
    <div class="watermark watermark-paid">{{ \App\Services\Documents\DocumentLabels::PAID_STAMP }}</div>
@endif
