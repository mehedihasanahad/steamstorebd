<?php

namespace App\Filament\Resources\GiftCardCategoryResource\Pages;

use App\Filament\Actions\ImportSpreadsheetAction;
use App\Filament\Resources\GiftCardCategoryResource;
use App\Support\Imports\GiftCardCategoryImport;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListGiftCardCategories extends ListRecords
{
    protected static string $resource = GiftCardCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportSpreadsheetAction::make()->importer(GiftCardCategoryImport::class),
            Actions\CreateAction::make(),
        ];
    }
}
