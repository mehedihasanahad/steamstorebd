<?php

namespace App\Filament\Resources\MainCategoryResource\Pages;

use App\Filament\Actions\ImportSpreadsheetAction;
use App\Filament\Resources\MainCategoryResource;
use App\Support\Imports\MainCategoryImport;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListMainCategories extends ListRecords
{
    protected static string $resource = MainCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportSpreadsheetAction::make()->importer(MainCategoryImport::class),
            Actions\CreateAction::make(),
        ];
    }
}
