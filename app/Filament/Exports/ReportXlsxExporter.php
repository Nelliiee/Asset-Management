<?php

namespace App\Filament\Exports;

use App\Models\Report;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportXlsxExporter
{
    /**
     * @param  Builder<Report>  $query
     */
    public function download(Builder $query): StreamedResponse
    {
        $path = $this->createDocument($query->with(['asset', 'reporter'])->get());

        return response()->streamDownload(function () use ($path): void {
            try {
                if (readfile($path) === false) {
                    throw new RuntimeException('Unable to read the generated report document.');
                }
            } finally {
                if (file_exists($path) && ! unlink($path)) {
                    throw new RuntimeException('Unable to remove the generated report document.');
                }
            }
        }, 'reports.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  iterable<Report>  $reports
     */
    private function createDocument(iterable $reports): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Reports');
        $headers = ['ID', 'Asset', 'Reporter', 'Description', 'Status', 'Created At', 'Updated At'];
        $sheet->fromArray([$headers], null, 'A1');
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);

        $rowNumber = 2;
        foreach ($reports as $report) {
            $sheet->fromArray([[
                (string) $report->getKey(),
                (string) ($report->asset?->name ?? ''),
                (string) ($report->reporter?->name ?? ''),
                (string) ($report->description ?? ''),
                str($report->status)->replace('_', ' ')->title()->toString(),
                $report->created_at?->format('Y-m-d H:i:s') ?? '',
                $report->updated_at?->format('Y-m-d H:i:s') ?? '',
            ]], null, "A{$rowNumber}");
            $rowNumber++;
        }

        foreach (range('A', 'G') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'reports-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary report spreadsheet.');
        }

        try {
            (new Xlsx($spreadsheet))->save($path);
        } catch (Throwable $exception) {
            if (file_exists($path)) {
                unlink($path);
            }
            throw new RuntimeException('Unable to create the XLSX spreadsheet.', previous: $exception);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $path;
    }
}
