<?php

namespace App\Domain\Reporting;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

final class ReportDownload
{
    /** @param iterable<list<int|string>> $rows */
    public function render(string $format, string $filename, iterable $rows, string $title = 'UniPass workspace report'): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($format === 'csv') {
            return response()->streamDownload(static function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    throw new \RuntimeException('Could not open the CSV output stream.');
                }
                try {
                    foreach ($rows as $row) {
                        $escaped = array_map(static fn ($cell) => is_string($cell) && preg_match('/^[\s\x00-\x20]*[=+@-]|^[\r\n\t]/u', $cell) ? "'".$cell : $cell, $row);
                        if (fputcsv($out, $escaped, ',', '"', '') === false) {
                            throw new \RuntimeException('Could not write a CSV row.');
                        }
                    }
                } finally {
                    fclose($out);
                }
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8'] + $headers);
        }

        // These formats are rendered in memory; CSV can stream the full range.
        $limit = $format === 'pdf' ? 1000 : 5000;
        $bounded = [];
        foreach ($rows as $row) {
            abort_if(count($bounded) >= $limit, 422, __('Use CSV or select a shorter date range for this export.'));
            $bounded[] = $row;
        }

        if ($format === 'pdf') {
            $options = new Options;
            $options->setIsRemoteEnabled(false);
            $options->setIsPhpEnabled(false);
            $pdf = new Dompdf($options);
            $pdf->loadHtml(view('reports.export', ['rows' => $bounded, 'title' => $title])->render(), 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ] + $headers);
        }

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('UniPass report');
        foreach (['A' => 58, 'B' => 20, 'C' => 24] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        foreach ($bounded as $index => $row) {
            foreach ($row as $column => $value) {
                $number = is_int($value) && $value <= 999999999999999 && $value >= -999999999999999;
                // Never infer a formula from organizer-provided text or round long money totals.
                $sheet->setCellValueExplicit([$column + 1, $index + 1], $number ? $value : (string) $value, $number ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }

        return response()->streamDownload(static function () use ($book): void {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] + $headers);
    }
}
