@page {
    margin: {{ $margin }};
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 0;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 1.3;
    color: #000000;
}

table {
    width: 100%;
    border-collapse: collapse;
}

td, th {
    vertical-align: top;
    padding: 0;
}

.num {
    text-align: right;
    white-space: nowrap;
}

.center {
    text-align: center;
}

.small {
    font-size: 7.5pt;
    color: #444444;
}

.dj-dot {
    font-family: "DejaVu Sans", sans-serif;
}

.kop {
    width: 100%;
    margin-bottom: 0;
}

.kop td {
    padding: 0;
    vertical-align: top;
}

.rule-double {
    width: 100%;
}

.rule-thick {
    border-top: 2.4pt solid #000000;
    height: 0;
    line-height: 0;
    font-size: 0;
}

.rule-thin {
    border-top: 0.6pt solid #000000;
    margin-top: 1.7pt;
    height: 0;
    line-height: 0;
    font-size: 0;
}

.watermark {
    position: fixed;
    top: 280pt;
    left: -40pt;
    right: -40pt;
    text-align: center;
    font-family: Helvetica, sans-serif;
    font-size: 112pt;
    font-weight: bold;
    letter-spacing: 10pt;
    color: rgba(0, 0, 0, 0.08);
    transform: rotate(-32deg);
    z-index: -100;
}

.watermark-paid {
    top: 410pt;
    font-size: 78pt;
    letter-spacing: 8pt;
    color: rgba(0, 110, 55, 0.14);
}

.pdf-footer {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    border-top: none;
    padding-top: 0;
    font-family: Helvetica, sans-serif;
    font-size: 6.8pt;
    font-style: italic;
    line-height: 1.2;
    color: #777777;
    text-align: center;
}

/* --------------------------------------------------------------------------
 * Invoice (A4 tegak)
 * ----------------------------------------------------------------------- */

body.doc-invoice {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    color: #000000;
}

.invoice-head {
    width: 100%;
    border-collapse: collapse;
}

.invoice-head > tbody > tr > td {
    vertical-align: top;
    padding: 0;
}

.invoice-company {
    width: 306pt;
}

.invoice-meta {
    width: 205pt;
}

.invoice-company .company-logo {
    margin-bottom: 4pt;
}

.invoice-company .company-logo img {
    max-height: 38pt;
    max-width: 140pt;
}

.invoice-company .kop-name {
    font-family: Times, serif;
    font-size: 26pt;
    font-weight: bold;
    line-height: 1.0;
    letter-spacing: 0;
}

.invoice-company .kop-line {
    font-family: Helvetica, sans-serif;
    font-size: 9pt;
    line-height: 11pt;
}

.invoice-company .kop-line.first {
    margin-top: 2pt;
}

.invoice-title {
    font-family: Helvetica, sans-serif;
    font-size: 26pt;
    font-weight: bold;
    line-height: 1.0;
    letter-spacing: 0;
    text-align: right;
}

.invoice-meta .meta {
    width: 100%;
    margin-top: 1.2pt;
    border-collapse: collapse;
}

.invoice-meta .meta td {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 14pt;
    padding: 0;
}

.invoice-meta .meta td.label {
    width: 72pt;
    text-align: left;
    white-space: nowrap;
}

.invoice-meta .meta td.colon {
    width: 10pt;
    text-align: left;
}

.invoice-meta .meta td.value {
    text-align: left;
}

.invoice-meta .meta td.value.bold {
    font-weight: bold;
}

.invoice-rule {
    margin-top: 9.7pt;
}

.invoice-party {
    margin-top: 9.9pt;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 13pt;
}

.invoice-party .party-name {
    font-weight: bold;
}

.invoice-subject {
    width: 100%;
    margin-top: 7.8pt;
    border-collapse: collapse;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 13pt;
}

.invoice-subject td {
    padding: 0;
}

.invoice-subject td.label {
    width: 90pt;
    white-space: nowrap;
}

.items {
    width: 511.28pt;
    margin-top: 13.4pt;
    margin-left: -0.8pt;
    border: 1.6pt solid #000000;
    border-collapse: collapse;
}

.items thead {
    display: table-header-group;
}

.items th {
    background: transparent;
    border-bottom: 1.6pt solid #000000;
    border-left: 1pt solid #000000;
    padding: 0;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    font-weight: bold;
    line-height: 13pt;
    text-align: left;
    vertical-align: middle;
}

.items td {
    border-left: 1pt solid #000000;
    padding: 0;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 13pt;
    vertical-align: top;
    word-wrap: break-word;
}

.items th:first-child,
.items td:first-child {
    border-left: none;
}

.items th.num,
.items td.num {
    text-align: right;
}

.items th.center,
.items td.center {
    text-align: center;
}

.items td.center,
.items td.num {
    vertical-align: middle;
}

.items .th-pad {
    padding: 3.8pt 6pt;
}

.items .th-pad-center {
    padding: 3.8pt 0;
}

.items .td-pad {
    padding: 4.15pt 5.5pt 7.35pt;
}

.items .td-pad-center {
    padding: 4.15pt 0 7.35pt;
}

.items .td-pad-qty {
    padding: 4.15pt 0 7.35pt;
}

.items .td-pad-amt {
    padding: 4.15pt 5.5pt 7.35pt;
}

.amt {
    width: 100%;
    margin: 0;
    border-collapse: collapse;
}

.items .amt td,
.summary .amt td {
    border: none !important;
    padding: 0 !important;
    height: auto !important;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 13pt;
    vertical-align: middle;
    word-wrap: normal;
}

.amt td.cur {
    text-align: left;
    white-space: nowrap;
}

.amt td.val {
    text-align: right;
    white-space: nowrap;
}

.items tbody tr {
    page-break-inside: avoid;
}

.items .items-spacer td {
    padding: 0;
    border-left: 1pt solid #000000;
    font-size: 0;
    line-height: 0;
}

.items .items-spacer td:first-child {
    border-left: none;
}

.invoice-after {
    width: 100%;
    margin-top: 0;
    border-collapse: collapse;
    page-break-inside: avoid;
}

.invoice-after > tbody > tr > td {
    vertical-align: top;
    padding: 0;
}

.invoice-left {
    width: 270pt;
    padding-top: 4.2pt !important;
    padding-right: 10pt !important;
}

.invoice-right {
    width: 231.28pt;
}

.terbilang-label {
    font-family: Helvetica, sans-serif;
    font-size: 9.5pt;
    font-weight: bold;
    line-height: 12pt;
}

.terbilang-value {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    font-style: italic;
    line-height: 13pt;
    margin-top: 1pt;
    margin-bottom: 2.9pt;
}

.bank-info {
    width: 100%;
    margin-bottom: 0;
    border-collapse: collapse;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    line-height: 13.8pt;
}

.bank-info td {
    padding: 0;
}

.bank-info td.label {
    width: 88pt;
    white-space: nowrap;
}

.invoice-small-note {
    font-family: Helvetica, sans-serif;
    font-size: 8.3pt;
    font-style: italic;
    line-height: 11pt;
    margin-top: 9.7pt;
    margin-bottom: 6.9pt;
}

.terms {
    font-family: Helvetica, sans-serif;
    font-size: 8.3pt;
    line-height: 11pt;
    margin-top: 0;
}

.terms-indent {
    padding-left: 36pt;
}

.summary {
    width: 231.28pt;
    margin-top: -0.8pt;
    border: 1.6pt solid #000000;
    border-collapse: collapse;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
}

.summary td {
    height: 19.8pt;
    padding: 0;
    vertical-align: middle;
}

.summary td.label {
    width: 136.9pt;
    border-right: 1pt solid #000000;
    text-align: right;
    white-space: nowrap;
}

.summary td.amount {
    text-align: right;
    white-space: nowrap;
}

.summary .cell-label {
    padding: 0 7.5pt 0 5pt;
}

.summary .cell-amount {
    padding: 0 5.5pt;
}

.summary tr td {
    border-bottom: 0.8pt solid #000000;
}

.summary tr:last-child td {
    border-bottom: none;
}

.summary tr.total-row td {
    border-top: 1.6pt solid #000000;
    border-bottom: 1.6pt solid #000000;
    font-weight: bold;
}

.summary tr.remaining-row td {
    border-top: 1.6pt solid #000000;
    border-bottom: none;
    font-weight: bold;
}

.summary tr.total-row td,
.summary tr.payment-row td,
.summary tr.remaining-row td {
    height: 19.4pt;
}

.signature-block {
    width: 191pt;
    margin-top: 14.6pt;
    margin-left: auto;
    margin-right: 0;
    text-align: center;
}

.signature-company {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    font-weight: bold;
    line-height: 13pt;
}

.signature-area {
    position: relative;
    width: 160pt;
    height: 62.8pt;
    margin: 0 auto;
}

.signature-area img.stamp {
    position: absolute;
    left: 0;
    top: 0;
    max-height: 63pt;
    max-width: 80pt;
}

.signature-area img.signature {
    position: absolute;
    right: 0;
    top: 6pt;
    max-height: 50pt;
    max-width: 92pt;
}

.signature-placeholder {
    position: absolute;
    left: 0;
    right: 0;
    top: 29.2pt;
    font-family: Helvetica, sans-serif;
    font-size: 8pt;
    font-style: italic;
    line-height: 10pt;
    color: #777777;
    text-align: center;
}

.signature-name {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    font-weight: bold;
    line-height: 13pt;
}

/* --------------------------------------------------------------------------
 * Penawaran (A4 tegak)
 * ----------------------------------------------------------------------- */

body.doc-quote {
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16pt;
    color: #000000;
}

.quote-head {
    text-align: center;
}

.quote-head .company-logo {
    margin-bottom: 2pt;
}

.quote-head .company-logo img {
    max-height: 48pt;
    max-width: 160pt;
}

.quote-company-name {
    position: relative;
    top: 1.4pt;
    font-family: Times, serif;
    font-size: 28pt;
    font-weight: bold;
    line-height: 0.93;
    letter-spacing: 0;
}

.quote-company-line {
    margin-top: 0;
    font-family: Times, serif;
    font-size: 10pt;
    line-height: 12pt;
}

.quote-rule {
    margin-top: 5.7pt;
}

.quote-date {
    margin-top: 17.8pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16pt;
    text-align: right;
}

.quote-meta {
    width: auto;
    margin-top: 12.2pt;
    border-collapse: collapse;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16.1pt;
}

.quote-meta td {
    padding: 0;
    vertical-align: top;
}

.quote-meta td.label {
    width: 58pt;
}

.quote-meta td.colon {
    width: 10pt;
}

.quote-meta td.value.bold {
    font-weight: bold;
}

.quote-party {
    margin-top: 16.4pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16.2pt;
}

.quote-party .party-name {
    font-weight: bold;
}

.quote-greeting {
    margin-top: 18.2pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16pt;
}

.quote-intro {
    margin-top: 16.6pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16.7pt;
    text-align: justify;
}

.quote-items-list {
    margin-top: 5.7pt;
}

.quote-items {
    width: 100%;
    margin: 0;
    border-collapse: collapse;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 15.6pt;
    page-break-inside: avoid;
}

.quote-items td {
    padding: 0;
    vertical-align: bottom;
}

.quote-items td.quote-bullet {
    width: 10.8pt;
    padding-left: 14pt !important;
    padding-right: 0 !important;
    vertical-align: top;
    font-family: "DejaVu Sans", sans-serif;
    white-space: nowrap;
}

.quote-desc {
    text-align: left;
}

.quote-leader {
    width: auto;
    padding: 0 !important;
    border-bottom: none;
}

.quote-leader div {
    height: 0;
    margin-bottom: 5pt;
    border-bottom: 0.7pt dotted #000000;
    font-size: 0;
    line-height: 0;
}

.quote-price {
    width: 68pt;
    padding-left: 0 !important;
    padding-right: 0 !important;
    text-align: right;
    white-space: nowrap;
}

.quote-total-rule {
    width: 120pt;
    height: 0;
    margin-top: 3.6pt;
    margin-left: auto;
    margin-right: 0;
    border-top: 0.8pt solid #000000;
    line-height: 0;
    font-size: 0;
}

.quote-summary {
    width: 205pt;
    margin-top: 1.6pt;
    margin-left: auto;
    margin-right: 0;
    border-collapse: collapse;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 15pt;
}

.quote-summary td {
    padding: 1pt 0;
}

.quote-summary td.label {
    text-align: left;
}

.quote-summary td.amount {
    text-align: right;
    white-space: nowrap;
}

.quote-summary tr.total-row td {
    font-weight: bold;
}

.quote-summary tr.sub-row td {
    font-weight: normal;
}

.terbilang {
    margin-top: 4.9pt;
    padding-left: 14pt;
    font-family: Times, serif;
    font-size: 11pt;
    font-style: italic;
    line-height: 14pt;
}

.terms-title {
    margin-top: 23.7pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    font-weight: bold;
    line-height: 16.5pt;
    page-break-after: avoid;
}

.terms-list {
    margin: 0;
    padding: 0;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16.75pt;
    page-break-inside: avoid;
}

.terms-item {
    margin: 0;
    padding: 0;
}

.quote-closing {
    margin-top: 12pt;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16.5pt;
    page-break-after: avoid;
}

.quote-signatures {
    width: 100%;
    margin-top: 17.1pt;
    border-collapse: collapse;
    page-break-inside: avoid;
}

.quote-signatures td {
    padding: 0;
    vertical-align: top;
    text-align: center;
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16pt;
}

.quote-signatures td.sig-left {
    width: 160pt;
}

.quote-signatures td.sig-right {
    width: 180pt;
}

.quote-signatures td.sig-gap {
    width: auto;
}

.quote-signatures .signature-area {
    position: relative;
    width: 160pt;
    height: 68.1pt;
    margin: 0 auto;
}

.quote-signatures .signature-area img.stamp {
    position: absolute;
    left: 0;
    top: 0;
    max-height: 67.5pt;
    max-width: 80pt;
}

.quote-signatures .signature-area img.signature {
    position: absolute;
    right: 0;
    top: 6pt;
    max-height: 54pt;
    max-width: 92pt;
}

.quote-signatures .signature-placeholder {
    position: absolute;
    left: 0;
    right: 0;
    top: 30.6pt;
    font-family: Helvetica, sans-serif;
    font-size: 8pt;
    font-style: italic;
    line-height: 10pt;
    color: #777777;
    text-align: center;
}

.quote-signatures .signature-name {
    font-family: Times, serif;
    font-size: 11.5pt;
    font-weight: bold;
    line-height: 16pt;
}

.quote-signatures .client-line {
    font-family: Times, serif;
    font-size: 11.5pt;
    line-height: 16pt;
}

.quote-signatures .client-date {
    margin-top: 0.4pt;
    font-family: Times, serif;
    font-size: 9.5pt;
    line-height: 12pt;
}

/* --------------------------------------------------------------------------
 * Kwitansi (A5 mendatar 210 x 148 mm)
 * ----------------------------------------------------------------------- */

body.doc-receipt {
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    color: #000000;
}

body.doc-receipt .watermark {
    top: 130pt;
    font-size: 76pt;
    letter-spacing: 8pt;
}

body.doc-receipt .watermark-paid {
    top: 190pt;
    font-size: 56pt;
    letter-spacing: 6pt;
}

.receipt-head {
    width: 100%;
    border-collapse: collapse;
}

.receipt-head > tbody > tr > td {
    vertical-align: top;
    padding: 0;
}

.receipt-kop {
    width: 345pt;
}

.receipt-bank {
    width: 190pt;
    font-size: 10pt;
    font-weight: bold;
    line-height: 13pt;
}

.receipt-bank-line {
    position: relative;
    top: -0.6pt;
    white-space: nowrap;
}

.receipt-bank .an-row {
    font-size: 9pt;
    line-height: 13pt;
}

.receipt-kop .kop {
    width: auto;
    margin-bottom: 0;
}

.receipt-kop .kop-logo-cell {
    width: 48pt;
    padding-right: 6pt !important;
}

.receipt-kop .kop-logo-cell img {
    max-height: 40pt;
    max-width: 44pt;
}

.receipt-kop .kop-name {
    position: relative;
    top: 3.2pt;
    font-family: Times, serif;
    font-size: 25pt;
    font-weight: bold;
    line-height: 0.85;
    letter-spacing: 0;
}

.receipt-kop .kop-line {
    margin-top: 0.3pt;
    font-family: Times, serif;
    font-size: 8.5pt;
    font-style: italic;
    line-height: 10.5pt;
    color: #000000;
}

.receipt-rule {
    margin-top: 3.1pt;
}

.receipt-title {
    margin-top: 15.9pt;
    font-family: Helvetica, sans-serif;
    font-size: 17pt;
    font-weight: bold;
    line-height: 17.1pt;
    letter-spacing: 0;
    text-align: center;
}

.receipt-title span {
    border-bottom: 1.3pt solid #000000;
    padding-bottom: 0;
}

.receipt-no {
    margin-top: 2.7pt;
    font-family: Helvetica, sans-serif;
    font-size: 10pt;
    font-weight: bold;
    line-height: 13pt;
    text-align: center;
}

.receipt-fields {
    width: 100%;
    margin-top: 7.2pt;
    border-collapse: collapse;
}

.receipt-fields td {
    padding: 0;
    vertical-align: bottom;
}

.receipt-fields tr.rrow td {
    height: 24.7pt;
}

.receipt-fields tr.receipt-blank td {
    height: 20.7pt;
}

.receipt-fields td.rlabel {
    width: 102pt;
    height: auto;
    padding-bottom: 1.4pt;
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
    vertical-align: bottom;
    white-space: nowrap;
}

.receipt-fields td.rcolon {
    width: 8pt;
    height: auto;
    padding-bottom: 1.4pt;
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
    vertical-align: bottom;
}

.receipt-fields td.rvalue {
    border-bottom: 0.7pt dotted #000000;
    padding: 0 0 0.6pt 4pt;
    font-family: Helvetica, sans-serif;
    font-size: 11.5pt;
    line-height: 15pt;
    vertical-align: bottom;
}

.receipt-fields td.rvalue.terbilang-value {
    font-size: 11pt;
    font-weight: bold;
    font-style: italic;
}

.receipt-box {
    margin-top: 14.7pt;
    padding: 5.9pt 16.2pt 7.8pt 14.5pt;
    border: 1.5pt solid #000000;
    border-radius: 10pt;
    page-break-inside: avoid;
}

.receipt-box-title {
    margin-bottom: 1pt;
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
}

.receipt-purpose {
    width: 100%;
    border-collapse: collapse;
}

.receipt-purpose td {
    padding: 0;
    vertical-align: top;
}

.receipt-purpose .purpose-text {
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
}

.receipt-purpose .purpose-amount {
    width: 100pt;
    padding-top: 2.9pt !important;
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
    text-align: right;
    white-space: nowrap;
}

.receipt-detail {
    padding-left: 14pt;
    font-family: Helvetica, sans-serif;
    font-size: 9.3pt;
    line-height: 13pt;
}

.receipt-meta {
    margin-top: 0;
    padding-left: 14pt;
    font-family: Helvetica, sans-serif;
    font-size: 9.3pt;
    line-height: 13pt;
}

.receipt-bottom {
    width: 100%;
    margin-top: 6pt;
    border-collapse: collapse;
}

.receipt-bottom > tbody > tr > td {
    vertical-align: top;
    padding: 0;
}

.receipt-bottom-left {
    width: 361pt;
    padding-top: 3.7pt !important;
}

.receipt-bottom-right {
    width: 174.28pt;
    padding-top: 1.8pt !important;
    text-align: center;
}

.receipt-amount-row {
    width: 100%;
    border-collapse: collapse;
}

.receipt-amount-row td {
    padding: 0;
    vertical-align: middle;
}

.receipt-amount-label {
    width: 60pt;
    font-family: Helvetica, sans-serif;
    font-size: 13pt;
    font-weight: bold;
    font-style: italic;
    line-height: 16pt;
    white-space: nowrap;
}

.receipt-amount-cell {
    padding-left: 6.2pt !important;
}

.receipt-amount-box {
    display: inline-block;
    padding: 5.2pt 53.5pt;
    border: 1.3pt solid #000000;
    font-family: Helvetica, sans-serif;
    font-size: 12.5pt;
    font-weight: bold;
    line-height: 16pt;
    transform: skewX(-20deg);
}

.receipt-amount-box span {
    display: inline-block;
    transform: skewX(20deg);
}

.receipt-note {
    margin-top: 18.3pt;
    font-family: Helvetica, sans-serif;
    font-size: 7.3pt;
    font-weight: bold;
    font-style: italic;
    line-height: 10pt;
    white-space: pre-wrap;
}

.receipt-stamp-note {
    margin-top: 2pt;
    font-family: Helvetica, sans-serif;
    font-size: 7pt;
    font-style: italic;
    line-height: 9pt;
    color: #444444;
}

.receipt-sign-date {
    font-family: Helvetica, sans-serif;
    font-size: 10.5pt;
    font-weight: bold;
    line-height: 14pt;
}

.receipt-bottom-right .signature-area {
    position: relative;
    width: 170pt;
    height: 38pt;
    margin: 5.9pt auto 0 auto;
}

.receipt-bottom-right .signature-area img.stamp {
    position: absolute;
    left: 50%;
    right: auto;
    margin-left: -30pt;
    top: -11pt;
    max-height: 60pt;
    max-width: 60pt;
}

.receipt-bottom-right .signature-area img.signature {
    position: absolute;
    left: 50%;
    right: auto;
    margin-left: -27pt;
    top: -8pt;
    max-height: 54pt;
    max-width: 54pt;
}

.receipt-bottom-right .signature-placeholder {
    position: absolute;
    left: 0;
    right: 0;
    top: 15pt;
    font-family: Helvetica, sans-serif;
    font-size: 8pt;
    font-style: italic;
    line-height: 10pt;
    color: #777777;
    text-align: center;
}

.receipt-sign-name {
    margin-top: 5.4pt;
    font-family: Helvetica, sans-serif;
    font-size: 9.3pt;
    font-weight: bold;
    line-height: 12pt;
}
