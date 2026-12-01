<?php

namespace App\Filament;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Building;
use App\Models\Category;
use App\Models\Classroom;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AssetXlsxTransfer
{
    private const MAX_IMPORT_ROWS = 5000;

    /**
     * @param  Builder<Asset>  $query
     */
    public function download(Builder $query): StreamedResponse
    {
        $path = $this->createDocument($query->with(['category', 'brand', 'classroom', 'building'])->get());

        return response()->streamDownload(function () use ($path): void {
            try {
                if (readfile($path) === false) {
                    throw new RuntimeException('Unable to read the generated asset document.');
                }
            } finally {
                if (file_exists($path) && ! unlink($path)) {
                    throw new RuntimeException('Unable to remove the generated asset document.');
                }
            }
        }, 'assets.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function import(string $path): int
    {
        $rows = $this->readRows($path);

        if (count($rows) < 2) {
            throw ValidationException::withMessages([
                'file' => 'The XLSX must contain a header row and at least one asset row.',
            ]);
        }

        if (count($rows) > self::MAX_IMPORT_ROWS + 1) {
            throw ValidationException::withMessages([
                'file' => 'The XLSX can contain no more than '.number_format(self::MAX_IMPORT_ROWS).' assets.',
            ]);
        }

        $headers = array_map(fn (string $header): string => str($header)->trim()->lower()->toString(), array_shift($rows));
        $duplicateHeaders = array_keys(array_filter(
            array_count_values($headers),
            fn (int $count): bool => $count > 1,
        ));

        if ($duplicateHeaders !== []) {
            throw ValidationException::withMessages([
                'file' => 'The XLSX contains duplicate columns: '.implode(', ', $duplicateHeaders).'.',
            ]);
        }

        $requiredHeaders = ['category', 'brand', 'name', 'serial number', 'classroom', 'building', 'status'];
        $missingHeaders = array_diff($requiredHeaders, $headers);

        if ($missingHeaders !== []) {
            throw ValidationException::withMessages([
                'file' => 'The XLSX is missing required columns: '.implode(', ', $missingHeaders).'.',
            ]);
        }

        $columnIndexes = array_flip($headers);
        $categories = $this->indexNames(Category::query()->get(['id', 'name']));
        $brands = $this->indexNames(Brand::query()->get(['id', 'name']));
        $buildings = $this->indexNames(Building::query()->get(['id', 'name']));
        $classrooms = Classroom::query()
            ->with('building:id,name')
            ->get(['id', 'building_id', 'room_number'])
            ->groupBy(fn (Classroom $classroom): string => $this->relationshipKey(
                (string) $classroom->building?->name,
                $classroom->room_number,
            ));

        $assets = [];
        $errors = [];
        $seenSerialNumbers = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;

            if (collect($row)->every(fn (string $value): bool => trim($value) === '')) {
                continue;
            }

            $values = [];

            foreach ($requiredHeaders as $header) {
                $values[$header] = trim($row[$columnIndexes[$header]] ?? '');
            }

            foreach (['expiry date'] as $optionalHeader) {
                $values[$optionalHeader] = trim($row[$columnIndexes[$optionalHeader]] ?? '');
            }

            foreach (['category', 'brand', 'name', 'serial number', 'classroom', 'building', 'status'] as $requiredHeader) {
                if ($values[$requiredHeader] === '') {
                    $errors[] = "Row {$rowNumber}: {$requiredHeader} is required.";
                }
            }

            if ($values['category'] !== '' && ! isset($categories[$this->normalizeName($values['category'])])) {
                $errors[] = "Row {$rowNumber}: category \"{$values['category']}\" was not found.";
            }

            if ($values['brand'] !== '' && ! isset($brands[$this->normalizeName($values['brand'])])) {
                $errors[] = "Row {$rowNumber}: brand \"{$values['brand']}\" was not found.";
            }

            if ($values['building'] !== '' && ! isset($buildings[$this->normalizeName($values['building'])])) {
                $errors[] = "Row {$rowNumber}: building \"{$values['building']}\" was not found.";
            }

            $classroomMatches = $classrooms[$this->relationshipKey($values['building'], $values['classroom'])] ?? collect();

            if ($values['classroom'] !== '' && $values['building'] !== '' && $classroomMatches->count() !== 1) {
                $errors[] = "Row {$rowNumber}: classroom \"{$values['classroom']}\" was not found uniquely in building \"{$values['building']}\".";
            }

            $status = $this->normalizeStatus($values['status']);

            if ($values['status'] !== '' && $status === null) {
                $errors[] = "Row {$rowNumber}: status must be Available, In Use, Maintenance, or For Disposal.";
            }

            $serialNumber = $values['serial number'];

            if ($serialNumber !== '') {
                $serialKey = $this->normalizeName($serialNumber);

                if (isset($seenSerialNumbers[$serialKey])) {
                    $errors[] = "Row {$rowNumber}: serial number \"{$serialNumber}\" is duplicated in this XLSX.";
                } elseif (Asset::query()->where('serial_number', $serialNumber)->exists()) {
                    $errors[] = "Row {$rowNumber}: serial number \"{$serialNumber}\" already exists.";
                }

                $seenSerialNumbers[$serialKey] = true;
            }

            $expiryDate = null;

            if ($values['expiry date'] !== '') {
                try {
                    $expiryDate = CarbonImmutable::parse($values['expiry date']);
                } catch (Throwable) {
                    $errors[] = "Row {$rowNumber}: expiry date is invalid.";
                }
            }

            if (
                $values['category'] !== ''
                && isset($categories[$this->normalizeName($values['category'])])
                && $values['brand'] !== ''
                && isset($brands[$this->normalizeName($values['brand'])])
                && $values['building'] !== ''
                && isset($buildings[$this->normalizeName($values['building'])])
                && $classroomMatches->count() === 1
                && $values['name'] !== ''
                && $serialNumber !== ''
                && $status !== null
                && ($values['expiry date'] === '' || $expiryDate !== null)
            ) {
                $assets[] = [
                    'category_id' => $categories[$this->normalizeName($values['category'])]['id'],
                    'brand_id' => $brands[$this->normalizeName($values['brand'])]['id'],
                    'building_id' => $buildings[$this->normalizeName($values['building'])]['id'],
                    'classroom_id' => $classroomMatches->first()->id,
                    'name' => $values['name'],
                    'serial_number' => $serialNumber,
                    'expiry_date' => $expiryDate,
                    'status' => $status,
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'file' => implode("\n", $errors),
            ]);
        }

        if ($assets === []) {
            throw ValidationException::withMessages([
                'file' => 'The XLSX does not contain any asset rows to import.',
            ]);
        }

        DB::transaction(function () use ($assets): void {
            foreach ($assets as $attributes) {
                Asset::query()->create($attributes);
            }
        });

        return count($assets);
    }

    /**
     * @param  iterable<Asset>  $assets
     */
    private function createDocument(iterable $assets): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Assets');
        $headers = ['Asset Code', 'Category', 'Brand', 'Name', 'Serial Number', 'Classroom', 'Building', 'Status', 'Expiry Date'];
        $sheet->fromArray([$headers], null, 'A1');
        $sheet->getStyle('A1:I1')->getFont()->setBold(true);

        $rowNumber = 2;
        foreach ($assets as $asset) {
            $sheet->fromArray([[
                (string) $asset->asset_code,
                (string) ($asset->category?->name ?? ''),
                (string) ($asset->brand?->name ?? ''),
                (string) $asset->name,
                (string) $asset->serial_number,
                (string) ($asset->classroom?->room_number ?? ''),
                (string) ($asset->building?->name ?? ''),
                str($asset->status)->replace('_', ' ')->title()->toString(),
                $asset->expiry_date?->format('Y-m-d') ?? '',
            ]], null, "A{$rowNumber}");
            $rowNumber++;
        }

        foreach (range('A', 'I') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'assets-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary asset spreadsheet.');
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

    private function readRows(string $path): array
    {
        if (! is_file($path)) {
            throw ValidationException::withMessages(['file' => 'The uploaded XLSX file could not be found.']);
        }

        try {
            $spreadsheet = IOFactory::load($path);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'The uploaded file is not a valid XLSX workbook.']);
        }

        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
        $spreadsheet->disconnectWorksheets();

        return array_values(array_map(
            fn (array $row): array => array_map(
                fn (mixed $value): string => $value === null ? '' : (string) $value,
                array_values($row),
            ),
            $rows,
        ));
    }

    /**
     * @param  iterable<Category|Brand|Building>  $records
     * @return array<string, array{id: int, name: string}>
     */
    private function indexNames(iterable $records): array
    {
        $indexed = [];

        foreach ($records as $record) {
            $key = $this->normalizeName($record->name);

            if (isset($indexed[$key])) {
                $indexed[$key] = null;

                continue;
            }

            $indexed[$key] = ['id' => $record->id, 'name' => $record->name];
        }

        return array_filter($indexed);
    }

    private function relationshipKey(string $building, string $classroom): string
    {
        return $this->normalizeName($building).'|'.$this->normalizeName($classroom);
    }

    private function normalizeName(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function normalizeStatus(string $status): ?string
    {
        $normalized = str($status)->trim()->lower()->replace([' ', '-'], '_')->toString();

        return in_array($normalized, ['available', 'in_use', 'maintenance', 'for_disposal'], true)
            ? $normalized
            : null;
    }
}
