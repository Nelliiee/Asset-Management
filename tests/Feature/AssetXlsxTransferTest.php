<?php

namespace Tests\Feature;

use App\Filament\AssetXlsxTransfer;
use App\Models\Asset;
use App\Models\Brand;
use App\Models\Building;
use App\Models\Category;
use App\Models\Classroom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AssetXlsxTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_export_downloads_an_xlsx_with_asset_data(): void
    {
        [$category, $brand, $building, $classroom] = $this->createRelationships();
        Asset::factory()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'building_id' => $building->id,
            'classroom_id' => $classroom->id,
            'name' => 'Test laptop',
            'serial_number' => 'SN-TEST-001',
            'status' => 'in_use',
        ]);

        $response = app(AssetXlsxTransfer::class)->download(Asset::query());

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type'),
        );
        $this->assertSame('attachment; filename=assets.xlsx', $response->headers->get('Content-Disposition'));

        ob_start();
        $response->getCallback()();
        $document = ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'assets-test-');
        $this->assertNotFalse($path);
        file_put_contents($path, $document);

        try {
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $values = $sheet->toArray();
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        $this->assertContains('Test laptop', $values[1]);
        $this->assertContains('SN-TEST-001', $values[1]);
        $this->assertContains($category->name, $values[1]);
        $this->assertContains($brand->name, $values[1]);
        $this->assertContains($classroom->room_number, $values[1]);
        $this->assertContains($building->name, $values[1]);
        $this->assertContains('In Use', $values[1]);
    }

    public function test_asset_import_reads_xlsx_table_rows_and_creates_assets(): void
    {
        [$category, $brand, $building, $classroom] = $this->createRelationships();
        $path = $this->createXlsx([
            ['Category', 'Brand', 'Name', 'Serial Number', 'Classroom', 'Building', 'Status', 'Expiry Date'],
            [$category->name, $brand->name, 'Imported laptop', 'SN-IMPORT-001', $classroom->room_number, $building->name, 'In Use', '2027-12-31'],
        ]);

        try {
            $count = app(AssetXlsxTransfer::class)->import($path);
        } finally {
            unlink($path);
        }

        $asset = Asset::query()->where('serial_number', 'SN-IMPORT-001')->firstOrFail();

        $this->assertSame(1, $count);
        $this->assertSame('Imported laptop', $asset->name);
        $this->assertSame($category->id, $asset->category_id);
        $this->assertSame($brand->id, $asset->brand_id);
        $this->assertSame($classroom->id, $asset->classroom_id);
        $this->assertSame($building->id, $asset->building_id);
        $this->assertSame('in_use', $asset->status);
        $this->assertSame('2027-12-31', $asset->expiry_date->toDateString());
    }

    public function test_invalid_asset_xlsx_rows_are_rejected_without_partial_import(): void
    {
        $path = $this->createXlsx([
            ['Category', 'Brand', 'Name', 'Serial Number', 'Classroom', 'Building', 'Status', 'Expiry Date'],
            ['Missing category', 'Missing brand', 'Invalid asset', 'SN-INVALID-001', 'Unknown room', 'Unknown building', 'Unknown status', ''],
        ]);

        try {
            try {
                app(AssetXlsxTransfer::class)->import($path);
                $this->fail('Invalid asset rows should not be imported.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('category', $exception->errors()['file'][0]);
                $this->assertStringContainsString('status', $exception->errors()['file'][0]);
            }
        } finally {
            unlink($path);
        }

        $this->assertDatabaseMissing('assets', ['serial_number' => 'SN-INVALID-001']);
    }

    /**
     * @return array{Category, Brand, Building, Classroom}
     */
    private function createRelationships(): array
    {
        $category = Category::factory()->create(['name' => 'Computers']);
        $brand = Brand::factory()->create(['name' => 'Acme']);
        $building = Building::factory()->create(['name' => 'Main Building']);
        $classroom = Classroom::factory()->create([
            'building_id' => $building->id,
            'room_number' => 'A-101',
            'floor' => 1,
        ]);

        return [$category, $brand, $building, $classroom];
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    private function createXlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'assets-import-test-');
        $this->assertNotFalse($path);
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
