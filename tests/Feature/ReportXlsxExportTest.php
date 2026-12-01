<?php

namespace Tests\Feature;

use App\Filament\Exports\ReportXlsxExporter;
use App\Models\Asset;
use App\Models\Building;
use App\Models\Classroom;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportXlsxExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_export_downloads_an_xlsx_containing_report_data(): void
    {
        $building = Building::factory()->create();
        $classroom = Classroom::factory()->create([
            'building_id' => $building->id,
            'floor' => 1,
        ]);
        $asset = Asset::factory()->create([
            'building_id' => $building->id,
            'classroom_id' => $classroom->id,
            'name' => 'Test laptop',
        ]);
        $reporter = User::factory()->create(['name' => 'Test reporter']);

        $report = Report::factory()->create([
            'asset_id' => $asset->id,
            'reporter_id' => $reporter->id,
            'description' => "Broken screen <urgent>\nNeeds repair",
            'status' => 'in_progress',
        ]);

        $response = app(ReportXlsxExporter::class)->download(Report::query());
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type'),
        );
        $this->assertSame('attachment; filename=reports.xlsx', $response->headers->get('Content-Disposition'));

        ob_start();
        $response->getCallback()();
        $document = ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'reports-test-');
        $this->assertNotFalse($path);
        file_put_contents($path, $document);

        try {
            $spreadsheet = IOFactory::load($path);
            $values = $spreadsheet->getActiveSheet()->toArray();
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        $this->assertContains('Test laptop', $values[1]);
        $this->assertContains('Test reporter', $values[1]);
        $this->assertContains((string) $report->id, $values[1]);
        $this->assertStringContainsString('Broken screen <urgent>', $values[1][3]);
        $this->assertStringContainsString('Needs repair', $values[1][3]);
        $this->assertContains('In Progress', $values[1]);
    }
}
