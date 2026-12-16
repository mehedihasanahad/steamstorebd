<?php

namespace App\Support\Imports;

use App\Models\GiftCard;
use App\Models\GiftCardCategory;
use Illuminate\Validation\Rule;

/**
 * Denominations from a spreadsheet, images excluded.
 *
 * Each row names its product by slug, and a row whose product is missing is
 * refused and reported -- the same contract as the product import, one level
 * down.
 *
 * Stock is never imported. A code-pool card counts its codes, which arrive
 * through the code importer, and a manual card's count is a promise an admin
 * makes by hand.
 */
class GiftCardImport extends SpreadsheetImport
{
    public static function label(): string
    {
        return 'gift cards';
    }

    public static function template(): array
    {
        return [
            'gift_card_category_slug' => 'steam-wallet',
            'name'                    => 'Steam Wallet $10',
            'slug'                    => 'steam-wallet-10',
            'denomination'            => '10',
            'denomination_currency'   => 'USD',
            'denomination_bdt'        => '1200',
            'buy_price_bdt'           => '1150',
            'price_bdt'               => '1250',
            'compare_at_price_bdt'    => '',
            'min_quantity'            => '1',
            'max_quantity'            => '10',
            'badge_text'              => 'Best Value',
            'description'             => 'Delivered as a Steam Wallet code.',
            'fulfilment_type'         => 'code_pool',
            'delivery_eta_label'      => 'Instant',
            'price_watch_enabled'     => 'yes',
            'sort_order'              => '0',
        ];
    }

    protected function rules(array $row): array
    {
        return [
            'gift_card_category_slug' => ['required', 'string', 'exists:gift_card_categories,slug'],
            'name'                    => ['required', 'string', 'max:255'],
            'slug'                    => ['required', 'string', 'max:255', 'unique:gift_cards,slug'],
            'denomination'            => ['required', 'numeric', 'min:0'],
            'denomination_currency'   => ['nullable', 'string', 'max:10'],
            'denomination_bdt'        => ['required', 'numeric', 'min:0'],
            'buy_price_bdt'           => ['nullable', 'numeric', 'min:0'],
            'price_bdt'               => ['required', 'numeric', 'min:0'],
            'compare_at_price_bdt'    => ['nullable', 'numeric', 'min:0'],
            'min_quantity'            => ['nullable', 'integer', 'min:1'],
            'max_quantity'            => ['nullable', 'integer', 'min:1'],
            'fulfilment_type'         => ['nullable', Rule::in(array_keys(GiftCard::FULFILMENT_TYPES))],
            'sort_order'              => ['nullable', 'integer'],
        ];
    }

    protected function messages(): array
    {
        return parent::messages() + [
            'gift_card_category_slug.required' => 'No gift card category slug given — every card belongs to a product.',
            'gift_card_category_slug.exists'   => 'No gift card category has the slug :input — create that product first, then import this row again.',
            'fulfilment_type.in'               => 'Unknown delivery method :input. Use code_pool, manual or credentials.',
        ];
    }

    protected function store(array $row): ?string
    {
        GiftCard::create([
            'category_id'           => GiftCardCategory::where('slug', $row['gift_card_category_slug'])->value('id'),
            'name'                  => $row['name'],
            'slug'                  => $row['slug'],
            'denomination'          => $this->decimal($row, 'denomination'),
            'denomination_currency' => $this->value($row, 'denomination_currency') ?? 'USD',
            'denomination_bdt'      => $this->decimal($row, 'denomination_bdt'),
            'buy_price_bdt'         => $this->decimal($row, 'buy_price_bdt'),
            'price_bdt'             => $this->decimal($row, 'price_bdt'),
            'compare_at_price_bdt'  => $this->decimal($row, 'compare_at_price_bdt'),
            'min_quantity'          => $this->integer($row, 'min_quantity', 1),
            'max_quantity'          => $this->integer($row, 'max_quantity', 10),
            'badge_text'            => $this->value($row, 'badge_text'),
            'description'           => $this->value($row, 'description'),
            'fulfilment_type'       => $this->value($row, 'fulfilment_type') ?? GiftCard::FULFILMENT_CODE_POOL,
            'delivery_eta_label'    => $this->value($row, 'delivery_eta_label'),
            'price_watch_enabled'   => $this->boolean($row, 'price_watch_enabled', true),
            'sort_order'            => $this->integer($row, 'sort_order'),
            'is_active'             => false,
        ]);

        return null;
    }
}
