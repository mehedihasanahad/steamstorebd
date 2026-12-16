<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MainCategoryResource\Pages;
use App\Models\CatalogSection;
use App\Models\MainCategory;
use App\Rules\ImageAspectRatio;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class MainCategoryResource extends Resource
{
    protected static ?string $model = MainCategory::class;
    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';
    protected static ?string $navigationGroup = 'Catalog';
    protected static ?int $navigationSort = 0;
    protected static ?string $navigationLabel = 'Brands / Main Categories';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Brand Info')
                ->schema([
                    Forms\Components\Select::make('catalog_section_id')
                        ->label('Section')
                        ->options(fn () => CatalogSection::orderBy('sort_order')->pluck('name', 'id'))
                        ->searchable()
                        ->nullable()
                        ->placeholder('— Select section —')
                        ->helperText('Which top-level section this brand lives under.')
                        ->columnSpanFull(),
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn($state, Forms\Set $set) => $set('slug', Str::slug($state))),
                    Forms\Components\TextInput::make('slug')
                        ->required()
                        ->unique(ignoreRecord: true),
                    Forms\Components\Textarea::make('description')
                        ->rows(3),
                    Forms\Components\TextInput::make('icon')
                        ->placeholder('🎮  or  heroicon-o-tag'),
                    Forms\Components\FileUpload::make('image')
                        ->label('Brand Cover Image')
                        ->image()
                        ->disk('public')
                        ->directory('images/main-categories')
                        ->maxSize(5120)
                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                        ->imageResizeMode('cover')
                        ->imageResizeTargetWidth('560')
                        ->imageResizeTargetHeight('420')
                        ->imageResizeUpscale(false)
                        ->imageEditor()
                        ->imageEditorAspectRatios(['4:3'])
                        ->rules([new ImageAspectRatio(4, 3, 560)])
                        ->helperText('4:3 landscape — 560×420, the same as a product image, because this stands in for one wherever a product has none of its own. The homepage brand rail is a slightly wider 16:10 box, so a thin strip of the top and bottom is trimmed there. Anything bigger is shrunk on upload.'),
                    Forms\Components\TextInput::make('sort_order')
                        ->numeric()
                        ->default(0),
                    Forms\Components\Toggle::make('is_active')
                        ->default(true),
                ])->columns(2),

            Forms\Components\Section::make('How to Redeem')
                ->description('Step-by-step redemption instructions shown on the brand page and product pages')
                ->schema([
                    Forms\Components\RichEditor::make('how_to_redeem')
                        ->label('')
                        ->toolbarButtons(['bold', 'italic', 'h3', 'bulletList', 'orderedList', 'link'])
                        ->placeholder("Example:\n1. Open the app/website and sign in\n2. Go to Settings → Gift Card or Wallet\n3. Enter your code and tap Redeem\n4. Balance added instantly")
                        ->columnSpanFull(),
                ])->collapsible(),

            Forms\Components\Section::make('SEO')
                ->description('Search engine optimization for this brand page (/brand/{slug})')
                ->schema([
                    Forms\Components\TextInput::make('seo_title')
                        ->label('SEO Title')
                        ->placeholder('Buy Steam Gift Cards in Bangladesh')
                        ->helperText('Aim for under 45 characters. " — Steam Store BD" is added automatically.')
                        ->maxLength(70),
                    Forms\Components\Textarea::make('seo_description')
                        ->label('Meta Description')
                        ->helperText('Shown under the title in Google. Aim for 120–160 characters.')
                        ->rows(3)
                        ->maxLength(165),
                    Forms\Components\RichEditor::make('seo_content')
                        ->label('SEO Content')
                        ->toolbarButtons(['bold', 'italic', 'h2', 'h3', 'bulletList', 'orderedList', 'link'])
                        ->columnSpanFull(),
                ])->columns(2)->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('catalogSection.name')
                    ->label('Section')
                    ->badge()
                    ->color('success')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\ImageColumn::make('image')
                    ->disk('public')
                    ->height(48)
                    ->width(34),
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('slug')->color('gray'),
                Tables\Columns\TextColumn::make('giftCardCategories_count')
                    ->label('Sub-categories')
                    ->counts('giftCardCategories'),
                Tables\Columns\TextColumn::make('sort_order')->sortable(),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->filters([
                Tables\Filters\SelectFilter::make('catalog_section_id')
                    ->label('Section')
                    ->options(fn () => CatalogSection::orderBy('sort_order')->pluck('name', 'id')),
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
            'index'  => Pages\ListMainCategories::route('/'),
            'create' => Pages\CreateMainCategory::route('/create'),
            'edit'   => Pages\EditMainCategory::route('/{record}/edit'),
        ];
    }
}
