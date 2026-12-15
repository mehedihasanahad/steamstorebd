<?php

namespace App\Filament\Resources\BlockedEmailDomainResource\Pages;

use App\Filament\Resources\BlockedEmailDomainResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlockedEmailDomain extends CreateRecord
{
    protected static string $resource = BlockedEmailDomainResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by_admin_id'] = auth()->id();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
