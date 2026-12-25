@page {
    margin: {{ $margin }};
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 0;
    font-family: "DejaVu Sans", sans-serif;
    font-size: 9pt;
    line-height: 1.35;
    color: #111111;
}

table {
    width: 100%;
    border-collapse: collapse;
}

td, th {
    vertical-align: top;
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

.kop {
    width: 100%;
    margin-bottom: 12pt;
}

.kop td {
    vertical-align: middle;
}

.kop-logo-cell {
    width: 64pt;
    padding-right: 8pt;
}

.kop-logo-cell img {
    max-height: 52pt;
    max-width: 60pt;
}

.kop-name {
    font-size: 15pt;
    font-weight: bold;
    letter-spacing: 0.6pt;
}

.kop-line {
    font-size: 8pt;
    color: #333333;
}

.kop-center {
    text-align: center;
    border-bottom: 1.2pt solid #111111;
    padding-bottom: 8pt;
    margin-bottom: 14pt;
}

.kop-center .kop-name {
    font-size: 16pt;
}

.kop-center .kop-logo-cell img {
    max-height: 48pt;
}

.doc-title {
    font-size: 17pt;
    font-weight: bold;
    letter-spacing: 1pt;
    text-align: right;
    margin-bottom: 4pt;
}

.meta td {
    font-size: 8.5pt;
    padding: 0.5pt 0;
}

.meta td:first-child {
    width: 68pt;
}

.meta td:nth-child(2) {
    width: 8pt;
}

.party {
    font-size: 8.5pt;
}

.party-label {
    width: 46pt;
}

.party-colon {
    width: 8pt;
}

.party-line {
    padding-left: 54pt;
}

.subject-table {
    margin: 10pt 0 10pt 0;
    font-size: 8.5pt;
}

.subject-table .label {
    width: 86pt;
}

.subject-table td:nth-child(2) {
    width: 8pt;
}

.items {
    margin-top: 4pt;
    border-top: 1pt solid #111111;
}

.items thead {
    display: table-header-group;
}

.items th {
    background: #eeeeee;
    border-bottom: 0.8pt solid #111111;
    padding: 4pt 3pt;
    font-size: 8pt;
    text-align: left;
}

.items th.num {
    text-align: right;
}

.items td {
    border-bottom: 0.4pt solid #cccccc;
    padding: 4pt 3pt;
    font-size: 8.5pt;
    word-wrap: break-word;
}

.items tr {
    page-break-inside: avoid;
}

.col-no {
    width: 24pt;
}

.col-qty {
    width: 56pt;
}

.col-price {
    width: 82pt;
}

.col-amount {
    width: 82pt;
}

.summary {
    width: 46%;
    margin-left: 54%;
    margin-top: 8pt;
    font-size: 8.5pt;
}

.summary td {
    padding: 2pt 0;
}

.summary td:first-child {
    padding-right: 8pt;
}

.summary .total-row td {
    border-top: 1pt solid #111111;
    border-bottom: 0.6pt solid #111111;
    font-weight: bold;
    padding: 3pt 0;
}

.summary .remaining-row td {
    border-top: 0.8pt solid #111111;
    font-weight: bold;
    padding-top: 3pt;
}

.bottom-grid {
    margin-top: 14pt;
}

.bottom-grid > tbody > tr > td {
    vertical-align: top;
}

.bottom-left {
    width: 60%;
    padding-right: 14pt;
}

.bottom-right {
    width: 40%;
}

.terbilang {
    font-size: 8.5pt;
    font-style: italic;
    margin-bottom: 8pt;
}

.bank-info {
    font-size: 8pt;
    margin-bottom: 6pt;
}

.bank-info td {
    padding: 0.5pt 0;
}

.bank-info td:first-child {
    width: 78pt;
}

.bank-info td:nth-child(2) {
    width: 8pt;
}

.terms {
    font-size: 8pt;
    margin-top: 3pt;
}

.signature-company {
    font-size: 8.5pt;
    font-weight: bold;
}

.signature-area {
    position: relative;
    width: 160pt;
    height: 58pt;
    margin: 2pt 0;
}

.signature-area img.stamp {
    position: absolute;
    left: 0;
    top: 0;
    max-height: 58pt;
    max-width: 80pt;
}

.signature-area img.signature {
    position: absolute;
    right: 0;
    top: 6pt;
    max-height: 46pt;
    max-width: 92pt;
}

.signature-name {
    font-size: 8pt;
}

.signature-table td {
    vertical-align: top;
}

.signature-table .signature-gap {
    width: 18pt;
}

.signature-empty-line {
    margin-top: 48pt;
    border-top: 0.6pt solid #111111;
    padding-top: 2pt;
    font-size: 8pt;
    width: 150pt;
}

.watermark {
    position: fixed;
    top: 280pt;
    left: -40pt;
    right: -40pt;
    text-align: center;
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
    border-top: 0.4pt solid #cccccc;
    padding-top: 3pt;
    font-size: 7pt;
    color: #777777;
    text-align: center;
}

.quote-place-date {
    text-align: right;
    font-size: 8.5pt;
    margin-bottom: 8pt;
}

.quote-meta {
    width: auto;
    margin-bottom: 10pt;
    font-size: 8.5pt;
}

.quote-meta td {
    padding: 0.5pt 0;
}

.quote-meta td:first-child {
    width: 66pt;
}

.quote-meta td:nth-child(2) {
    width: 8pt;
}

.quote-body {
    font-size: 8.5pt;
}

.quote-body p {
    margin: 5pt 0;
    text-align: justify;
}

.quote-items {
    margin: 8pt 0;
}

.quote-items td {
    padding: 2.5pt 0;
    font-size: 8.5pt;
}

.quote-bullet {
    width: 14pt;
}

.quote-price {
    width: 100pt;
}

.quote-summary {
    width: 42%;
    margin-left: 58%;
    margin-top: 4pt;
}

.terms-title {
    font-size: 8.5pt;
    font-weight: bold;
    margin-top: 8pt;
}

.terms-list {
    margin: 3pt 0 6pt 14pt;
    padding: 0;
    font-size: 8.5pt;
}

.terms-list li {
    margin-bottom: 1.5pt;
}

.quote-signatures {
    margin-top: 18pt;
}

.quote-signatures td {
    width: 50%;
    vertical-align: top;
}

.receipt-sheet {
    font-size: 8.5pt;
}

.receipt-head {
    margin-bottom: 6pt;
}

.receipt-head > tbody > tr > td {
    vertical-align: top;
}

.receipt-kop {
    width: 58%;
}

.receipt-bank {
    width: 42%;
    font-size: 8pt;
}

.receipt-bank td:first-child {
    width: 42pt;
}

.receipt-bank td:nth-child(2) {
    width: 7pt;
}

.receipt-kop .kop {
    margin-bottom: 0;
}

.receipt-kop .kop-name {
    font-size: 13pt;
}

.receipt-title {
    text-align: center;
    font-size: 15pt;
    font-weight: bold;
    letter-spacing: 2pt;
    margin-top: 2pt;
}

.receipt-no {
    text-align: center;
    font-size: 9pt;
    font-weight: bold;
    margin-bottom: 8pt;
}

.receipt-body td {
    padding: 2.5pt 0;
    vertical-align: top;
}

.receipt-body .rlabel {
    width: 96pt;
}

.receipt-body .rcolon {
    width: 8pt;
}

.receipt-body .receipt-amount td {
    border-top: 0.6pt solid #111111;
    border-bottom: 0.6pt solid #111111;
    font-weight: bold;
    padding: 4pt 0;
}

.receipt-list {
    margin: 0 0 2pt 12pt;
    padding: 0;
}

.receipt-list li {
    margin-bottom: 1pt;
}

.receipt-note {
    font-size: 7.5pt;
    margin-top: 6pt;
    white-space: pre-wrap;
}

.receipt-stamp-note {
    font-size: 7pt;
    color: #444444;
    margin-top: 3pt;
}

.receipt-foot {
    margin-top: 8pt;
}

.receipt-foot td.receipt-sign {
    width: 46%;
    text-align: center;
}

.receipt-foot .signature-area {
    margin-left: auto;
    margin-right: auto;
    height: 48pt;
}

.receipt-foot .signature-area img.stamp {
    left: 28pt;
    max-height: 48pt;
}

.receipt-foot .signature-area img.signature {
    right: 20pt;
    max-height: 40pt;
}
