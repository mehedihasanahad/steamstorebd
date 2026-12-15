<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customer list, and the block switch.
 *
 * Read-and-block only: there is no create, and no edit form. An admin who
 * needs to change somebody's name or address has the customer do it, and an
 * account is never made from here -- which keeps this screen unable to mint
 * an admin.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;
    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?string $navigationGroup = 'Customers';
    protected static ?string $navigationLabel = 'Accounts';
    protected static ?int $navigationSort = 1;

    /** The count worth seeing at a glance is the one that needs attention. */
    public static function getNavigationBadge(): ?string
    {
        $blocked = static::getModel()::blocked()->count();

        return $blocked > 0 ? (string) $blocked : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (User $user) => $user->email),

                Tables\Columns\TextColumn::make('email')
                    ->label('E-mail')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('phone')
                    ->label('Phone')
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('orders_count')
                    ->label('Orders')
                    ->counts('orders')
                    ->sortable()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('wallet_balance')
                    ->label('Wallet')
                    ->formatStateUsing(fn ($state) => format_bdt($state))
                    ->sortable()
                    ->alignEnd(),

                Tables\Columns\IconColumn::make('is_admin')
                    ->label('Admin')
                    ->boolean()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('blocked_at')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state) => $state ? 'danger' : 'success')
                    ->formatStateUsing(fn (?string $state) => $state ? 'Blocked' : 'Active')
                    ->default('')
                    ->description(fn (User $user) => $user->blocked_reason)
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Joined')
                    ->date('d M Y')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('blocked')
                    ->label('Blocked')
                    ->placeholder('Everyone')
                    ->trueLabel('Blocked only')
                    ->falseLabel('Active only')
                    ->queries(
                        true: fn (Builder $query) => $query->blocked(),
                        false: fn (Builder $query) => $query->notBlocked(),
                        blank: fn (Builder $query) => $query,
                    ),

                Tables\Filters\TernaryFilter::make('is_admin')->label('Admins'),

                Tables\Filters\TernaryFilter::make('email_verified_at')
                    ->label('Verified address')
                    ->nullable(),
            ])
            ->actions([
                Tables\Actions\Action::make('block')
                    ->label('Block')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (User $user) => static::canBlock($user))
                    ->form([
                        Textarea::make('reason')
                            ->label('Reason')
                            ->placeholder('Disposable e-mail, fake orders, chargeback…')
                            ->helperText('Recorded against the account. The customer never sees it.')
                            ->rows(2)
                            ->maxLength(255),
                    ])
                    ->modalHeading('Block this account')
                    ->modalDescription('They will be signed out immediately and will not be able to sign in, reset their password, or order again.')
                    ->modalSubmitActionLabel('Block them')
                    ->action(function (User $record, array $data) {
                        $record->block($data['reason'] ?? null, auth()->user());

                        Notification::make()
                            ->title($record->name . ' is blocked')
                            ->body('Any session they had is now dead.')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('unblock')
                    ->label('Unblock')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (User $user) => $user->isBlocked())
                    ->requiresConfirmation()
                    ->modalHeading('Unblock this account')
                    ->modalDescription(fn (User $user) => $user->blocked_reason
                        ? 'They were blocked for: ' . $user->blocked_reason
                        : 'They will be able to sign in again.')
                    ->action(function (User $record) {
                        $record->unblock();

                        Notification::make()->title($record->name . ' can sign in again')->success()->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('block')
                    ->label('Block selected')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Block the selected accounts')
                    ->modalDescription('Your own account and other admins are skipped.')
                    ->form([
                        Textarea::make('reason')
                            ->label('Reason')
                            ->placeholder('Disposable e-mail sign-up wave')
                            ->rows(2)
                            ->maxLength(255),
                    ])
                    ->action(function (\Illuminate\Support\Collection $records, array $data) {
                        $blocked = $records
                            ->filter(fn (User $user) => static::canBlock($user))
                            ->each(fn (User $user) => $user->block($data['reason'] ?? null, auth()->user()))
                            ->count();

                        Notification::make()
                            ->title($blocked . ' ' . str('account')->plural($blocked) . ' blocked')
                            ->body($blocked < $records->count() ? 'Admins and your own account were skipped.' : null)
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * Who an admin is allowed to block.
     *
     * Not yourself, for the obvious reason, and not another admin -- taking
     * the panel away from a colleague is an account-level decision, not a
     * moderation one, and a compromised admin session should not be able to
     * lock the real admins out while it works.
     */
    protected static function canBlock(User $user): bool
    {
        return ! $user->isBlocked()
            && ! $user->is_admin
            && $user->id !== auth()->id();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('orders');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
        ];
    }
}
