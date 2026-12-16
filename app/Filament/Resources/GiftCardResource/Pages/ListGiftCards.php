<?php

namespace App\Filament\Resources\GiftCardResource\Pages;

use App\Filament\Actions\ImportSpreadsheetAction;
use App\Filament\Resources\GiftCardResource;
use App\Support\Imports\GiftCardImport;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListGiftCards extends ListRecords
{
    protected static string $resource = GiftCardResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportSpreadsheetAction::make()->importer(GiftCardImport::class),
            Actions\CreateAction::make(),
        ];
    }
}
