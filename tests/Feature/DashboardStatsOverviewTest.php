<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Livewire\BlogPostsChart;
use App\Livewire\GroupAssetsPerTerminal;
use App\Livewire\StatsOverview;
use App\Models\Asset;
use App\Models\AssetGroup;
use App\Models\Building;
use App\Models\Classroom;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class DashboardStatsOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_registers_stats_overview_widget(): void
    {
        $dashboard = new Dashboard;
        $method = new ReflectionMethod(Dashboard::class, 'getHeaderWidgets');
        $method->setAccessible(true);

        $widgets = $method->invoke($dashboard);

        $this->assertSame([StatsOverview::class, GroupAssetsPerTerminal::class, BlogPostsChart::class], $widgets);
    }

    public function test_group_assets_per_terminal_widget_lists_assets_by_terminal(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $building = Building::factory()->create();
        $classroom = Classroom::factory()->create([
            'building_id' => $building->id,
            'floor' => 1,
        ]);
        $assetGroup = AssetGroup::query()->create([
            'name' => 'Computer Set 1',
            'classroom_id' => $classroom->id,
        ]);

        Asset::factory()->create([
            'name' => 'Monitor',
            'terminal_number' => 'TN-001',
            'asset_group_id' => $assetGroup->id,
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'name' => 'Keyboard',
            'terminal_number' => 'TN-001',
            'asset_group_id' => $assetGroup->id,
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'name' => 'Unassigned',
            'terminal_number' => null,
            'asset_group_id' => $assetGroup->id,
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);

        Livewire::test(GroupAssetsPerTerminal::class)
            ->assertSee('Group Assets per Terminal')
            ->assertSee('TN-001')
            ->assertSee('Computer Set 1')
            ->assertSee('Monitor')
            ->assertSee('Keyboard')
            ->assertDontSee('Unassigned');
    }

    public function test_blog_posts_chart_uses_real_asset_status_counts(): void
    {
        $building = Building::factory()->create([
            'code' => 'building-1',
        ]);
        $classroom = Classroom::factory()->create([
            'building_id' => $building->id,
            'code' => 'classroom-1',
            'floor' => 1,
        ]);

        Asset::factory()->create([
            'status' => 'available',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'status' => 'available',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'status' => 'in_use',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'status' => 'maintenance',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);
        Asset::factory()->create([
            'status' => 'for_disposal',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);

        $widget = new BlogPostsChart;
        $method = new ReflectionMethod(BlogPostsChart::class, 'getData');
        $method->setAccessible(true);

        $data = $method->invoke($widget);

        $this->assertSame(['Total assets', 'Available', 'In use', 'Maintenance', 'For disposal'], $data['labels']);
        $this->assertSame([5, 2, 1, 1, 1], $data['datasets'][0]['data']);
    }

    public function test_stats_overview_includes_for_disposal_count(): void
    {
        $building = Building::factory()->create([
            'code' => 'building-2',
        ]);
        $classroom = Classroom::factory()->create([
            'building_id' => $building->id,
            'code' => 'classroom-2',
            'floor' => 2,
        ]);

        Asset::factory()->create([
            'status' => 'for_disposal',
            'classroom_id' => $classroom->id,
            'building_id' => $building->id,
        ]);

        $widget = new StatsOverview;
        $method = new ReflectionMethod(StatsOverview::class, 'getStats');
        $method->setAccessible(true);

        $stats = $method->invoke($widget);

        $this->assertSame('For disposal', $stats[4]->getLabel());
        $this->assertSame(1, $stats[4]->getValue());
    }
}
