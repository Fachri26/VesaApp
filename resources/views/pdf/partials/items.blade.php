@if ($variant === 'quote')
    @php
        $quoteRows = $view['items'];
        if (count($quoteRows) === 0) {
            $quoteRows = [[
                'quote_description' => '-',
                'amount_text' => 'Rp 0',
            ]];
        }
    @endphp
    <div class="quote-items-list">
        @foreach ($quoteRows as $item)
            @php
                $quoteDescription = (string) ($item['quote_description'] ?? '-');
                $quoteAmount = (string) ($item['amount_text'] ?? 'Rp 0');
                $descriptionWidth = \App\Services\Documents\Pdf\PdfTextWidth::width($quoteDescription, 'Times-Roman', 11.5) + 5;
                $descriptionWidth = min($descriptionWidth, 367.48);
                $priceWidth = \App\Services\Documents\Pdf\PdfTextWidth::width($quoteAmount, 'Times-Roman', 11.5) + 5;
            @endphp
            <table class="quote-items">
                <tr>
                    <td class="quote-bullet">&bull;</td>
                    <td class="quote-desc" style="width: {{ number_format($descriptionWidth, 2, '.', '') }}pt;">{{ $quoteDescription }}</td>
                    <td class="quote-leader"><div></div></td>
                    <td class="quote-price" style="width: {{ number_format($priceWidth, 2, '.', '') }}pt;">{{ $quoteAmount }}</td>
                </tr>
            </table>
        @endforeach
    </div>
@else
    @php
        $invoiceItems = $view['items'];
        $itemCount = count($invoiceItems);
        $lineCount = 0;
        foreach ($invoiceItems as $invoiceItem) {
            $words = preg_split('/\s+/', trim((string) ($invoiceItem['description'] ?? ''))) ?: [''];
            $lines = 1;
            $current = '';
            foreach ($words as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;
                if ($current === '' || \App\Services\Documents\Pdf\PdfTextWidth::width($candidate, 'Helvetica', 10) <= 238) {
                    $current = $candidate;
                } else {
                    $lines++;
                    $current = $word;
                }
            }
            $lineCount += $lines;
        }
        $spacerHeight = max(0, 232.8 - 13 * $lineCount - 12 * $itemCount);
        $splitMoney = function (string $amount): array {
            $pos = strrpos($amount, ' ');
            if ($pos === false) {
                return ['', $amount];
            }
            return [substr($amount, 0, $pos), substr($amount, $pos + 1)];
        };
    @endphp
    <table class="items">
        <thead>
            <tr>
                <th class="center" style="width: 28.7pt;"><div class="th-pad-center">No.</div></th>
                <th class="center" style="width: 249pt;"><div class="th-pad">Uraian</div></th>
                <th class="center" style="width: 43pt;"><div class="th-pad">Jml</div></th>
                <th class="center" style="width: 94pt;"><div class="th-pad">Harga satuan</div></th>
                <th class="center" style="width: 90.7pt;"><div class="th-pad">Jumlah</div></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($invoiceItems as $item)
                @php
                    [$unitPrefix, $unitValue] = $splitMoney((string) $item['unit_price_text']);
                    [$amountPrefix, $amountValue] = $splitMoney((string) $item['amount_text']);
                @endphp
                <tr>
                    <td class="center"><div class="td-pad-center">{{ $item['number'] }}</div></td>
                    <td><div class="td-pad">{{ $item['description'] }}</div></td>
                    <td class="center"><div class="td-pad-qty">{{ $item['qty_text'] }}</div></td>
                    <td class="num"><div class="td-pad-amt"><table class="amt"><tr><td class="cur">{{ $unitPrefix }}</td><td class="val">{{ $unitValue }}</td></tr></table></div></td>
                    <td class="num"><div class="td-pad-amt"><table class="amt"><tr><td class="cur">{{ $amountPrefix }}</td><td class="val">{{ $amountValue }}</td></tr></table></div></td>
                </tr>
            @empty
                <tr>
                    <td class="center"><div class="td-pad-center">-</div></td>
                    <td><div class="td-pad">-</div></td>
                    <td class="center"><div class="td-pad-qty">-</div></td>
                    <td class="num"><div class="td-pad-amt"><table class="amt"><tr><td class="cur">Rp</td><td class="val">0</td></tr></table></div></td>
                    <td class="num"><div class="td-pad-amt"><table class="amt"><tr><td class="cur">Rp</td><td class="val">0</td></tr></table></div></td>
                </tr>
            @endforelse
            @if ($spacerHeight > 0)
                <tr class="items-spacer">
                    <td style="height: {{ $spacerHeight }}pt;"></td>
                    <td style="height: {{ $spacerHeight }}pt;"></td>
                    <td style="height: {{ $spacerHeight }}pt;"></td>
                    <td style="height: {{ $spacerHeight }}pt;"></td>
                    <td style="height: {{ $spacerHeight }}pt;"></td>
                </tr>
            @endif
        </tbody>
    </table>
@endif
