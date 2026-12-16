<?php

namespace App\Support\Imports;

use App\Models\CatalogSection;
use App\Models\MainCategory;

/**
 * Brands from a spreadsheet, images excluded.
 *
 * The section column is optional and takes a section slug. An unknown one is
 * refused rather than quietly dropped, because a brand with no section is
 * invisible in the mega-menu and that is a hard thing to notice later.
 */
class MainCategoryImport extends SpreadsheetImport
{
    public static function label(): string
    {
        return 'brands';
    }

    public static function template(): array
    {
        return [
            'name'                 => 'Steam',
            'slug'                 => 'steam',
            'catalog_section_slug' => 'gift-cards',
            'description'          => 'Top up your Steam Wallet instantly.',
            'icon'                 => 'heroicon-o-tag',
            'sort_order'           => '0',
            'how_to_redeem'        => '1. Sign in to Steam 2. Click Add Funds 3. Enter your code',
            'seo_title'            => 'Buy Steam Gift Cards in Bangladesh',
            'seo_description'      => 'Steam wallet codes delivered instantly, paid for with bKash or Nagad.',
            'seo_keywords'         => 'steam gift card, steam wallet bd',
            'seo_content'          => '',
        ];
    }

    protected function rules(array $row): array
    {
        return [
            'name'                 => ['required', 'string', 'max:255'],
            'slug'                 => ['required', 'string', 'max:255', 'unique:main_categories,slug'],
            'catalog_section_slug' => ['nullable', 'string', 'exists:catalog_sections,slug'],
            'sort_order'           => ['nullable', 'integer'],
        ];
    }

    protected function messages(): array
    {
        return parent::messages() + [
            'catalog_section_slug.exists' => 'No section has the slug :input — create that section first, then import this row again.',
        ];
    }

    protected function store(array $row): ?string
    {
        MainCategory::create([
            'name'               => $row['name'],
            'slug'               => $row['slug'],
            'catalog_section_id' => $this->sectionId($this->value($row, 'catalog_section_slug')),
            'description'        => $this->value($row, 'description'),
            'icon'               => $this->value($row, 'icon'),
            'sort_order'         => $this->integer($row, 'sort_order'),
            'how_to_redeem'      => $this->value($row, 'how_to_redeem'),
            'seo_title'          => $this->value($row, 'seo_title'),
            'seo_description'    => $this->value($row, 'seo_description'),
            'seo_keywords'       => $this->value($row, 'seo_keywords'),
            'seo_content'        => $this->value($row, 'seo_content'),
            'is_active'          => false,
        ]);

        return null;
    }

    private function sectionId(?string $slug): ?int
    {
        return $slug === null
            ? null
            : CatalogSection::where('slug', $slug)->value('id');
    }
}
