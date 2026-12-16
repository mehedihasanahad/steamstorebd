<?php

namespace App\Filament\Resources;

use App\Filament\Resources\GiftCardResource\Pages;
use App\Models\CompetitorListing;
use App\Models\GiftCard;
use App\Models\GiftCardCategory;
use App\Rules\ImageAspectRatio;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class GiftCardResource extends Resource
{
    protected static ?string $model = GiftCard::class;
    protected static ?string $navigationIcon = 'heroicon-o-gift';
    protected static ?string $navigationGroup = 'Catalog';
    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Basic Info')->schema([
                Forms\Components\Select::make('category_id')
                    ->label('Category')
                    ->options(GiftCardCategory::where('is_active', true)->pluck('name', 'id'))
                    ->required(),
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn($state, Forms\Set $set) => $set('slug', Str::slug($state))),
                Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
                Forms\Components\TextInput::make('badge_text')->placeholder('Best Value'),
                Forms\Components\FileUpload::make('image')
                    ->label('Gift Card Image')
                    ->image()
                    ->disk('public')
                    ->directory('images/gift-cards')
                    ->maxSize(5120)
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->imageResizeMode('cover')
                    ->imageResizeTargetWidth('160')
                    ->imageResizeTargetHeight('160')
                    ->imageResizeUpscale(false)
                    ->imageEditor()
                    ->imageEditorAspectRatios(['1:1'])
                    ->rules([new ImageAspectRatio(1, 1, 160)])
                    ->helperText('Square — 160×160. A denomination is only ever drawn as a 40–48px square tile in the picker, cart and checkout, never as a card, so it wants a square and needs far fewer pixels than a product image. Leave this empty to reuse the product artwork.'),
            ])->columns(2),

            Forms\Components\Section::make('Pricing')->schema([
                Forms\Components\TextInput::make('denomination')
                    ->numeric()
                    ->required()
                    ->label('Denomination Amount'),
                Forms\Components\TextInput::make('denomination_currency')
                    ->required()
                    ->default('USD')
                    ->label('Denomination Currency')
                    ->placeholder('USD, INR, EUR, GBP …')
                    ->maxLength(10),
                Forms\Components\TextInput::make('denomination_bdt')->numeric()->required()->prefix('৳'),
                Forms\Components\TextInput::make('buy_price_bdt')
                    ->numeric()
                    ->nullable()
                    ->prefix('৳')
                    ->label('Buy Price (Cost)')
                    ->helperText('Your purchase cost — used to calculate profit'),
                Forms\Components\TextInput::make('price_bdt')->numeric()->required()->prefix('৳')->label('Sell Price'),
                Forms\Components\TextInput::make('compare_at_price_bdt')
                    ->numeric()
                    ->nullable()
                    ->prefix('৳')
                    ->label('Compare-at Price')
                    ->helperText('Shown struck through above the sell price. Leave blank for no discount badge.'),
                Forms\Components\TextInput::make('min_quantity')
                    ->numeric()
                    ->minValue(1)
                    ->default(1)
                    ->label('Minimum per order'),
                Forms\Components\TextInput::make('max_quantity')
                    ->numeric()
                    ->minValue(1)
                    ->default(10)
                    ->label('Maximum per order'),
                Forms\Components\TextInput::make('sort_order')->numeric()->default(0),
            ])->columns(2),

            Forms\Components\Section::make('Price Watch')
                ->description('Read what a competitor charges for this card every night at 10 PM, so the morning starts with a list of cards worth repricing. Nothing here changes a price by itself.')
                ->schema([
                    Forms\Components\Toggle::make('price_watch_enabled')
                        ->label('Watch competitor prices')
                        ->default(true)
                        ->helperText('Off = this card is left out of the nightly check. Use it for cards bought on a fixed contract, bundles, and anything deliberately not priced against the market. The URL below is kept either way.'),

                    Forms\Components\Repeater::make('competitorListings')
                        ->relationship()
                        ->label('Competitor pages')
                        ->schema([
                            Forms\Components\Select::make('provider')
                                ->label('Source')
                                ->options(CompetitorListing::providerOptions())
                                ->default(CompetitorListing::PROVIDER_G2A)
                                ->required()
                                // One page per source: two rows for the same
                                // shop would be two answers to one question.
                                ->distinct()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            Forms\Components\TextInput::make('url')
                                ->label('Product page URL')
                                ->url()
                                ->required()
                                ->maxLength(2048)
                                ->placeholder('https://www.g2a.com/...')
                                ->helperText('Paste the exact product page, matching this denomination and region. A link to a search or a category page cannot be read.'),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->maxItems(max(1, count(CompetitorListing::providerOptions())))
                        ->addActionLabel('Add a competitor page')
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Fulfilment')
                ->description('How this card reaches the buyer after payment.')
                ->schema([
                    Forms\Components\Select::make('fulfilment_type')
                        ->label('Delivery method')
                        ->options(GiftCard::FULFILMENT_TYPES)
                        ->default(GiftCard::FULFILMENT_CODE_POOL)
                        ->required()
                        ->live()
                        ->helperText('Gift cards and software keys use the code pool. Top-ups and subscriptions need an admin.'),
                    Forms\Components\TextInput::make('delivery_eta_label')
                        ->label('Delivery time shown to buyers')
                        ->placeholder('Instant  /  5–30 minutes')
                        ->maxLength(255),
                    Forms\Components\TextInput::make('manual_stock')
                        ->label('Stock on hand')
                        ->numeric()
                        ->minValue(0)
                        ->default(0)
                        ->helperText('How many you can still fulfil. Code-pool cards count their codes instead.')
                        // Hidden for code-pool cards: their stock comes from the
                        // code table, so an editable number here would be ignored.
                        ->visible(fn (Forms\Get $get) => $get('fulfilment_type') !== GiftCard::FULFILMENT_CODE_POOL),
                ])->columns(2),

            Forms\Components\Section::make('Details')->schema([
                Forms\Components\Textarea::make('description')->rows(4)->columnSpanFull(),
                Forms\Components\Toggle::make('is_active')->default(true),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('category.name')->badge(),
                Tables\Columns\TextColumn::make('denomination')
                    ->label('Denomination')
                    ->formatStateUsing(fn($record) => format_card_denomination($record->denomination, $record->denomination_currency)),
                Tables\Columns\TextColumn::make('buy_price_bdt')
                    ->label('Buy Price')
                    ->formatStateUsing(fn($state) => $state ? format_bdt($state) : '—'),
                Tables\Columns\TextColumn::make('price_bdt')
                    ->label('Sell Price')
                    ->formatStateUsing(fn($state) => format_bdt($state))
                    ->description(fn (GiftCard $record) => $record->isDeal()
                        ? 'was ' . format_bdt($record->compare_at_price_bdt) . ' (-' . $record->discountPercent() . '%)'
                        : null),
                Tables\Columns\TextColumn::make('profit_margin')
                    ->label('Margin')
                    ->getStateUsing(fn($record) => $record->buy_price_bdt
                        ? format_bdt($record->price_bdt - $record->buy_price_bdt)
                        : '—')
                    ->color(fn($record) => $record->buy_price_bdt && ($record->price_bdt - $record->buy_price_bdt) > 0 ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('fulfilment_type')
                    ->label('Delivery')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        GiftCard::FULFILMENT_MANUAL      => 'Manual',
                        GiftCard::FULFILMENT_CREDENTIALS => 'Credentials',
                        default                          => 'Code pool',
                    })
                    ->color(fn (string $state) => $state === GiftCard::FULFILMENT_CODE_POOL ? 'gray' : 'warning')
                    ->toggleable(),
                Tables\Columns\BadgeColumn::make('stock_count')
                    ->label('Stock')
                    ->color(fn($state) => $state > 5 ? 'success' : ($state > 0 ? 'warning' : 'danger')),
                Tables\Columns\ToggleColumn::make('is_active'),
                Tables\Columns\ToggleColumn::make('price_watch_enabled')
                    ->label('Watch')
                    // Toggleable from the list because deciding which cards to
                    // watch is a pass over the whole catalogue, not a visit to
                    // one card at a time.
                    ->tooltip('Include this card in the nightly competitor price check')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('sort_order')->sortable(),
            ])
            ->defaultSort('sort_order')
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')
                    ->options(GiftCardCategory::pluck('name', 'id'))
                    ->label('Category'),

                Tables\Filters\TernaryFilter::make('price_watch_enabled')
                    ->label('Price watch')
                    ->placeholder('Any')
                    ->trueLabel('Watched')
                    ->falseLabel('Not watched'),

                Tables\Filters\Filter::make('has_competitor_url')
                    ->label('Has a competitor URL')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereHas('competitorListings')),
            ])
            ->actions([Tables\Actions\EditAction::make()])
            ->bulkActions([Tables\Actions\BulkActionGroup::make([
                // Everything an import creates arrives switched off, so
                // publishing a batch has to be one action rather than a
                // hundred visits to an edit page.
                Tables\Actions\BulkAction::make('activate')
                    ->label('Activate')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $records->each->update(['is_active' => true])),
                Tables\Actions\DeleteBulkAction::make(),
            ])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGiftCards::route('/'),
            'create' => Pages\CreateGiftCard::route('/create'),
            'edit' => Pages\EditGiftCard::route('/{record}/edit'),
        ];
    }
}
