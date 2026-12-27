<?php

namespace App\Services\Reports;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CashReportExporter
{
    /**
     * @param  list<array{tanggal: string, jenis: string, keterangan: string, kategori_atau_metode: string, referensi: string, nominal: int}>  $rows
     */
    public function csv(CashReport $report, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka buffer CSV.');
        }

        fwrite($handle, "\xEF\xBB\xBF");
        $lines = [
            ['tanggal', 'jenis', 'keterangan', 'kategori_atau_metode', 'referensi', 'nominal'],
        ];

        foreach ($rows as $row) {
            $lines[] = [
                $this->safeText($row['tanggal']),
                $this->safeText($row['jenis']),
                $this->safeText($row['keterangan']),
                $this->safeText($row['kategori_atau_metode']),
                $this->safeText($row['referensi']),
                (string) $row['nominal'],
            ];
        }

        $lines[] = ['#Ringkasan'];
        $lines[] = ['#Uang masuk', (string) $report->income];
        $lines[] = ['#Uang keluar', (string) $report->expense];
        $lines[] = ['#Laba bersih kas', (string) $report->net];
        $lines[] = ['#Entri belum dihitung', (string) $report->pending['total']];

        foreach ($lines as $line) {
            fwrite($handle, $this->csvLine($line)."\n");
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content === false ? '' : $content;
    }

    /**
     * @param  list<array{tanggal: string, jenis: string, keterangan: string, kategori_atau_metode: string, referensi: string, nominal: int}>  $rows
     */
    public function xlsx(CashReport $report, array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $rekap = $spreadsheet->getActiveSheet();
        $rekap->setTitle('Rekap');

        $rekap->setCellValue('A1', 'Rekap kas '.$report->label);
        $rekap->setCellValue('A3', 'Keterangan');
        $rekap->setCellValue('B3', 'Nilai');

        $rekap->setCellValue('A4', 'Uang masuk');
        $rekap->setCellValueExplicit('B4', $report->income, DataType::TYPE_NUMERIC);
        $rekap->getStyle('B4')->getNumberFormat()->setFormatCode('#,##0');

        $rekap->setCellValue('A5', 'Uang keluar');
        $rekap->setCellValueExplicit('B5', $report->expense, DataType::TYPE_NUMERIC);
        $rekap->getStyle('B5')->getNumberFormat()->setFormatCode('#,##0');

        $rekap->setCellValue('A6', 'Laba bersih kas');
        $rekap->setCellValueExplicit('B6', $report->net, DataType::TYPE_NUMERIC);
        $rekap->getStyle('B6')->getNumberFormat()->setFormatCode('#,##0');

        $row = 8;
        $rekap->setCellValue("A{$row}", 'Rincian pengeluaran per kategori');
        $row++;
        $rekap->setCellValue("A{$row}", 'Kategori');
        $rekap->setCellValue("B{$row}", 'Total');
        $rekap->setCellValue("C{$row}", 'Persentase');
        $row++;

        foreach ($report->categories as $category) {
            $rekap->setCellValueExplicit("A{$row}", $this->safeText($category['name']), DataType::TYPE_STRING);
            $rekap->setCellValueExplicit("B{$row}", $category['total'], DataType::TYPE_NUMERIC);
            $rekap->getStyle("B{$row}")->getNumberFormat()->setFormatCode('#,##0');
            $rekap->setCellValueExplicit("C{$row}", $category['percentage'].'%', DataType::TYPE_STRING);
            $row++;
        }

        if ($report->categories === []) {
            $rekap->setCellValueExplicit("A{$row}", 'Tidak ada pengeluaran terbayar', DataType::TYPE_STRING);
            $row++;
        }

        $row++;
        $rekap->setCellValue("A{$row}", 'Sumber uang masuk');
        $row++;
        foreach ($report->incomeSources as $source) {
            $rekap->setCellValueExplicit("A{$row}", $this->safeText($source['label']), DataType::TYPE_STRING);
            $rekap->setCellValueExplicit("B{$row}", $source['amount'], DataType::TYPE_NUMERIC);
            $rekap->getStyle("B{$row}")->getNumberFormat()->setFormatCode('#,##0');
            $row++;
        }

        $row++;
        $rekap->setCellValue("A{$row}", 'Entri belum dihitung');
        $rekap->setCellValueExplicit("B{$row}", $report->pending['total'], DataType::TYPE_NUMERIC);
        $row++;
        $rekap->setCellValue("A{$row}", 'Pengeluaran menunggu konfirmasi');
        $rekap->setCellValueExplicit("B{$row}", $report->pending['expense_waiting'], DataType::TYPE_NUMERIC);
        $row++;
        $rekap->setCellValue("A{$row}", 'Kasus bentrok terbuka');
        $rekap->setCellValueExplicit("B{$row}", $report->pending['conflict_cases'], DataType::TYPE_NUMERIC);
        $row++;
        $rekap->setCellValue("A{$row}", 'Pesan gagal belum ditinjau');
        $rekap->setCellValueExplicit("B{$row}", $report->pending['failed_messages'], DataType::TYPE_NUMERIC);

        $rekap->getColumnDimension('A')->setWidth(38);
        $rekap->getColumnDimension('B')->setWidth(18);
        $rekap->getColumnDimension('C')->setWidth(14);

        $detail = $spreadsheet->createSheet();
        $detail->setTitle('Rincian');
        $headers = ['tanggal', 'jenis', 'keterangan', 'kategori_atau_metode', 'referensi', 'nominal'];
        foreach ($headers as $index => $header) {
            $column = chr(ord('A') + $index);
            $detail->setCellValueExplicit("{$column}1", $header, DataType::TYPE_STRING);
        }

        $detailRow = 2;
        foreach ($rows as $entry) {
            $detail->setCellValueExplicit("A{$detailRow}", $this->safeText($entry['tanggal']), DataType::TYPE_STRING);
            $detail->setCellValueExplicit("B{$detailRow}", $this->safeText($entry['jenis']), DataType::TYPE_STRING);
            $detail->setCellValueExplicit("C{$detailRow}", $this->safeText($entry['keterangan']), DataType::TYPE_STRING);
            $detail->setCellValueExplicit("D{$detailRow}", $this->safeText($entry['kategori_atau_metode']), DataType::TYPE_STRING);
            $detail->setCellValueExplicit("E{$detailRow}", $this->safeText($entry['referensi']), DataType::TYPE_STRING);
            $detail->setCellValueExplicit("F{$detailRow}", $entry['nominal'], DataType::TYPE_NUMERIC);
            $detail->getStyle("F{$detailRow}")->getNumberFormat()->setFormatCode('#,##0');
            $detailRow++;
        }

        $lastRow = max(1, $detailRow - 1);
        $detail->freezePane('A2');
        $detail->setAutoFilter("A1:F{$lastRow}");

        foreach (range('A', 'F') as $column) {
            $detail->getColumnDimension($column)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $writer = new Xlsx($spreadsheet);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka buffer XLSX.');
        }
        $writer->save($handle);
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);
        $spreadsheet->disconnectWorksheets();

        return $content === false ? '' : $content;
    }

    public function safeText(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  list<string>  $cells
     */
    private function csvLine(array $cells): string
    {
        return implode(';', array_map(static function (string $cell): string {
            if (preg_match('/[;"\r\n]/', $cell) === 1) {
                return '"'.str_replace('"', '""', $cell).'"';
            }

            return $cell;
        }, $cells));
    }
}
