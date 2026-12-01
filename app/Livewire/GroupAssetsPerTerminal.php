<?php

namespace App\Livewire;

use App\Models\Asset;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class GroupAssetsPerTerminal extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Group Assets per Terminal')
            ->query(
                Asset::query()
                    ->with(['assetGroup', 'classroom'])
                    ->whereNotNull('asset_group_id')
                    ->whereNotNull('terminal_number')
                    ->orderBy('terminal_number')
                    ->orderBy('name'),
            )
            ->columns([
                TextColumn::make('terminal_number')
                    ->label('Terminal')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('assetGroup.name')
                    ->label('Asset Group')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Asset')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('classroom.room_number')
                    ->label('Classroom')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'available' => 'success',
                        'in_use' => 'warning',
                        'maintenance' => 'danger',
                        'for_disposal' => 'secondary',
                        default => 'primary',
                    }),
            ]);
    }
}
