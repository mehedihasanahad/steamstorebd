<?php

namespace App\Filament\Resources\BlockedEmailDomainResource\Pages;

use App\Filament\Resources\BlockedEmailDomainResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBlockedEmailDomains extends ListRecords
{
    protected static string $resource = BlockedEmailDomainResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Block a domain'),
        ];
    }
}
