<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EuronauticYachtResource\Pages;
use App\Models\EuronauticYacht;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class EuronauticYachtResource extends Resource
{
    protected static ?string $model = EuronauticYacht::class;
    protected static ?string $navigationGroup = 'Content';
    protected static ?string $navigationLabel = 'Euronautic Charter';
    protected static ?string $navigationIcon = 'heroicon-o-lifebuoy';
    protected static ?string $modelLabel = 'Euronautic yacht';
    protected static ?int $navigationSort = 4;

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->label('Yacht')->searchable(),
            Tables\Columns\TextColumn::make('custom_fields.euronautic_vessel_id')->label('Euronautic ID'),
            Tables\Columns\TextColumn::make('charterLocation.name')->label('Base'),
            Tables\Columns\TextColumn::make('price')->label('Weekly from')->money('EUR')->sortable(),
            Tables\Columns\IconColumn::make('translation_status')->label('Translations')->boolean(),
            Tables\Columns\TextColumn::make('state')->badge(),
            Tables\Columns\ViewColumn::make('sync_status')->view('filament.columns.sync-status')->label('WordPress'),
        ])->actions([Tables\Actions\ViewAction::make()]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Euronautic data')->columns(2)->schema([
                TextEntry::make('name')->label('Yacht'),
                TextEntry::make('custom_fields.euronautic_vessel_id')->label('Euronautic ID'),
                TextEntry::make('charterLocation.name')->label('Base'),
                TextEntry::make('custom_fields.year')->label('Year'),
                TextEntry::make('price')->label('Weekly from')->money('EUR'),
                TextEntry::make('state')->badge(),
                TextEntry::make('custom_fields.short_description.en')->label('Short description')->columnSpanFull(),
                TextEntry::make('custom_fields.description.en')->label('Description')->columnSpanFull(),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEuronauticYachts::route('/'),
            'view' => Pages\ViewEuronauticYacht::route('/{record}'),
        ];
    }
}
