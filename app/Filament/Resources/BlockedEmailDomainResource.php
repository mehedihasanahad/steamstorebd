<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BlockedEmailDomainResource\Pages;
use App\Models\BlockedEmailDomain;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * The domains an account may not be opened with.
 *
 * Kept editable here rather than in a config file because the list only works
 * if it grows: a new throwaway provider turns up in the orders long before
 * anyone gets round to a deploy, and the person who spots it is whoever is
 * looking at the orders.
 *
 * A domain entered here also covers everything under it, so "mailinator.com"
 * refuses "mail.mailinator.com" without a second row.
 */
class BlockedEmailDomainResource extends Resource
{
    protected static ?string $model = BlockedEmailDomain::class;
    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';
    protected static ?string $navigationGroup = 'Customers';
    protected static ?string $navigationLabel = 'Blocked e-mail domains';
    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('domain')
                ->label('Domain')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true)
                ->placeholder('mailinator.com')
                ->helperText('Just the domain. A pasted address or URL is trimmed down to it, and subdomains are covered automatically.')
                ->autofocus(),

            TextInput::make('note')
                ->label('Note')
                ->maxLength(255)
                ->placeholder('Why this one is here')
                ->columnSpanFull(),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('domain')
            ->columns([
                Tables\Columns\TextColumn::make('domain')
                    ->label('Domain')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('note')
                    ->label('Note')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('createdByAdmin.name')
                    ->label('Added by')
                    ->placeholder('Shipped with the site')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Added')
                    ->date('d M Y')
                    ->sortable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ])
            ->emptyStateHeading('No domains blocked yet')
            ->emptyStateDescription('Add one and sign-ups at that domain, and every subdomain of it, are refused.');
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListBlockedEmailDomains::route('/'),
            'create' => Pages\CreateBlockedEmailDomain::route('/create'),
            'edit'   => Pages\EditBlockedEmailDomain::route('/{record}/edit'),
        ];
    }
}
