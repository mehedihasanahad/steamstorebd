<?php

namespace App\Support\Imports;

use App\Models\GiftCardCategory;
use App\Models\MainCategory;
use App\Support\Region;
use Illuminate\Validation\Rule;

/**
 * Products from a spreadsheet, images excluded.
 *
 * Each row names its brand by slug. A row whose brand is not in the database
 * is refused and reported, so the admin can import the missing brands and
 * re-upload those rows -- rather than ending up with products hanging off
 * nothing.
 *
 * The FAQ and buyer-input columns are deliberately not importable: both are
 * lists of structured fields, and a spreadsheet cell is the wrong shape for
 * them. They are filled in on the product afterwards.
 */
class GiftCardCategoryImport extends SpreadsheetImport
{
    public static function label(): string
    {
        return 'products';
    }

    public static function template(): array
    {
        return [
            'main_category_slug' => 'steam',
            'name'               => 'Steam Wallet',
            'slug'               => 'steam-wallet',
            'region'             => 'GL',
            'region_group'       => 'steam-wallet',
            'description'        => 'Add funds to your Steam Wallet.',
            'long_description'   => '',
            'instructions'       => '',
            'icon'               => 'heroicon-o-tag',
            'sort_order'         => '0',
            'is_featured'        => 'no',
            'featured_sort'      => '0',
            'seo_title'          => 'Buy Steam Wallet Gift Card in Bangladesh',
            'seo_description'    => 'Steam Wallet codes for every denomination, delivered in minutes.',
        ];
    }

    protected function rules(array $row): array
    {
        return [
            'main_category_slug' => ['required', 'string', 'exists:main_categories,slug'],
            'name'               => ['required', 'string', 'max:255'],
            'slug'               => ['required', 'string', 'max:255', 'unique:gift_card_categories,slug'],
            'region'             => ['nullable', Rule::in(Region::codes())],
            'region_group'       => ['nullable', 'string', 'max:255'],
            'sort_order'         => ['nullable', 'integer'],
            'featured_sort'      => ['nullable', 'integer'],
            'seo_title'          => ['nullable', 'string', 'max:70'],
            'seo_description'    => ['nullable', 'string', 'max:165'],
        ];
    }

    protected function messages(): array
    {
        return parent::messages() + [
            'main_category_slug.required' => 'No main category slug given — every product belongs to a brand.',
            'main_category_slug.exists'   => 'No main category has the slug :input — create that brand first, then import this row again.',
            'region.in'                   => 'The region :input is not one this store sells to.',
        ];
    }

    protected function prepare(array $row): array
    {
        $row = parent::prepare($row);

        // Regions are stored as the two-letter code in upper case, and a sheet
        // typed by hand is as likely to say "gl" as "GL".
        if (($row['region'] ?? '') !== '') {
            $row['region'] = strtoupper(trim($row['region']));
        }

        return $row;
    }

    protected function store(array $row): ?string
    {
        GiftCardCategory::create([
            'main_category_id' => MainCategory::where('slug', $row['main_category_slug'])->value('id'),
            'name'             => $row['name'],
            'slug'             => $row['slug'],
            'region'           => $this->value($row, 'region'),
            'region_group'     => $this->value($row, 'region_group'),
            'description'      => $this->value($row, 'description'),
            'long_description' => $this->value($row, 'long_description'),
            'instructions'     => $this->value($row, 'instructions'),
            'icon'             => $this->value($row, 'icon'),
            'sort_order'       => $this->integer($row, 'sort_order'),
            'is_featured'      => $this->boolean($row, 'is_featured'),
            'featured_sort'    => $this->integer($row, 'featured_sort'),
            'seo_title'        => $this->value($row, 'seo_title'),
            'seo_description'  => $this->value($row, 'seo_description'),
            'is_active'        => false,
        ]);

        return null;
    }
}
