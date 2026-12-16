<?php

use App\Filament\Resources\GiftCardCategoryResource;
use App\Filament\Resources\GiftCardResource;
use App\Filament\Resources\MainCategoryResource;
use App\Models\CatalogSection;
use App\Models\GiftCard;
use App\Models\GiftCardCategory;
use App\Models\MainCategory;
use App\Support\Imports\GiftCardCategoryImport;
use App\Support\Imports\GiftCardImport;
use App\Support\Imports\MainCategoryImport;
use App\Support\Imports\Spreadsheet;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Bringing a catalog in from a spreadsheet.
 *
 * The three imports share one contract: create what the sheet describes minus
 * its images, leave every record switched off, and refuse — by row number and
 * with a reason — anything whose parent is missing or whose slug is taken.
 */

/** A workbook on disk, written from headers and rows. Returns its path. */
function importFixture(array $headers, array $rows, string $extension = 'xlsx'): string
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'import-' . uniqid() . '.' . $extension;

    if ($extension === 'csv') {
        $handle = fopen($path, 'w');

        foreach ([$headers, ...$rows] as $line) {
            fputcsv($handle, $line);
        }

        fclose($handle);

        return $path;
    }

    return Spreadsheet::write($path, $headers, $rows);
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'import-*') ?: [] as $leftover) {
        @unlink($leftover);
    }
});

describe('reading a sheet', function () {
    it('reads xlsx and csv the same way', function (string $extension) {
        $path = importFixture(['name', 'slug'], [['Steam', 'steam']], $extension);

        expect(Spreadsheet::rows($path))->toBe([
            2 => ['name' => 'Steam', 'slug' => 'steam'],
        ]);
    })->with(['xlsx', 'csv']);

    it('matches headers however they are capitalised or spaced', function () {
        $path = importFixture(['Name', 'Sort Order'], [['Steam', '3']]);

        expect(Spreadsheet::rows($path)[2])->toBe(['name' => 'Steam', 'sort_order' => '3']);
    });

    it('keeps row numbers in step with the file when a row is left blank', function () {
        $path = importFixture(['name', 'slug'], [
            ['Steam', 'steam'],
            ['', ''],
            ['Google Play', 'google-play'],
        ]);

        expect(array_keys(Spreadsheet::rows($path)))->toBe([2, 4]);
    });

    it('writes a sample workbook that reads back as the columns it was built from', function () {
        // The download writes to a tempnam() path, which has no extension at
        // all -- the name the browser sees is set by the response, not the file.
        $written = Spreadsheet::write(
            tempnam(sys_get_temp_dir(), 'import-template'),
            MainCategoryImport::headers(),
            [MainCategoryImport::example()],
        );

        rename($written, $path = $written . '.xlsx');

        expect(Spreadsheet::rows($path)[2])
            ->toBe(array_combine(MainCategoryImport::headers(), MainCategoryImport::example()));
    });
});

describe('importing brands', function () {
    it('creates every brand switched off', function () {
        $path = importFixture(
            ['name', 'slug', 'description', 'sort_order'],
            [
                ['Steam', 'steam', 'Steam wallet codes', '1'],
                ['Google Play', 'google-play', '', '2'],
            ],
        );

        $result = (new MainCategoryImport())->import($path);

        expect($result->created)->toBe(2)
            ->and($result->skipped)->toBe([]);

        $steam = MainCategory::where('slug', 'steam')->first();

        expect($steam->name)->toBe('Steam')
            ->and($steam->description)->toBe('Steam wallet codes')
            ->and($steam->sort_order)->toBe(1)
            ->and($steam->is_active)->toBeFalse()
            ->and($steam->image)->toBeNull();
    });

    it('builds a slug from the name when the column is blank', function () {
        $path = importFixture(['name', 'slug'], [['Google Play', '']]);

        (new MainCategoryImport())->import($path);

        expect(MainCategory::where('slug', 'google-play')->exists())->toBeTrue();
    });

    it('attaches the brand to a section by slug', function () {
        $section = CatalogSection::create(['name' => 'Software', 'slug' => 'software']);

        $path = importFixture(['name', 'slug', 'catalog_section_slug'], [['Office', 'office', 'software']]);

        (new MainCategoryImport())->import($path);

        expect(MainCategory::where('slug', 'office')->value('catalog_section_id'))->toBe($section->id);
    });

    it('names the row whose section does not exist, and imports the rest', function () {
        $path = importFixture(
            ['name', 'slug', 'catalog_section_slug'],
            [
                ['Office', 'office', 'software'],
                ['Steam', 'steam', 'gift-cards'],
            ],
        );

        $result = (new MainCategoryImport())->import($path);

        expect($result->created)->toBe(1)
            ->and($result->skipped[2])->toContain('software')
            ->and(MainCategory::where('slug', 'office')->exists())->toBeFalse()
            ->and(MainCategory::where('slug', 'steam')->exists())->toBeTrue();
    });

    it('refuses a slug that is already taken, in the database or earlier in the sheet', function () {
        MainCategory::create(['name' => 'Steam', 'slug' => 'steam']);

        $path = importFixture(
            ['name', 'slug'],
            [
                ['Steam again', 'steam'],
                ['Google Play', 'google-play'],
                ['Google Play again', 'google-play'],
            ],
        );

        $result = (new MainCategoryImport())->import($path);

        expect($result->created)->toBe(1)
            ->and($result->skippedCount())->toBe(2)
            ->and($result->skipped[2])->toContain('steam')
            ->and($result->skipped[4])->toContain('google-play');
    });

    it('refuses a row with no name', function () {
        $path = importFixture(['name', 'slug'], [['', 'steam']]);

        expect((new MainCategoryImport())->import($path)->skipped)->toHaveKey(2);
    });
});

describe('importing products', function () {
    beforeEach(function () {
        $this->brand = MainCategory::create(['name' => 'Steam', 'slug' => 'steam']);
    });

    it('hangs each product off the brand named by its slug', function () {
        $path = importFixture(
            ['main_category_slug', 'name', 'slug', 'region', 'is_featured', 'sort_order'],
            [['steam', 'Steam Wallet', 'steam-wallet', 'gl', 'yes', '4']],
        );

        $result = (new GiftCardCategoryImport())->import($path);

        expect($result->created)->toBe(1);

        $product = GiftCardCategory::where('slug', 'steam-wallet')->first();

        expect($product->main_category_id)->toBe($this->brand->id)
            ->and($product->region)->toBe('GL')
            ->and($product->is_featured)->toBeTrue()
            ->and($product->sort_order)->toBe(4)
            ->and($product->is_active)->toBeFalse();
    });

    it('names the rows whose main category is missing, and imports the rest', function () {
        $path = importFixture(
            ['main_category_slug', 'name', 'slug'],
            [
                ['steam', 'Steam Wallet', 'steam-wallet'],
                ['google-play', 'Play Credit', 'play-credit'],
                ['', 'Orphan', 'orphan'],
            ],
        );

        $result = (new GiftCardCategoryImport())->import($path);

        expect($result->created)->toBe(1)
            ->and($result->skipped[3])->toContain('google-play')
            ->and($result->skipped[4])->toContain('main category')
            ->and(GiftCardCategory::count())->toBe(1);
    });

    it('refuses a region this store does not sell to', function () {
        $path = importFixture(
            ['main_category_slug', 'name', 'slug', 'region'],
            [['steam', 'Steam Wallet', 'steam-wallet', 'ZZ']],
        );

        expect((new GiftCardCategoryImport())->import($path)->skipped[2])->toContain('ZZ');
    });
});

describe('importing gift cards', function () {
    beforeEach(function () {
        $brand = MainCategory::create(['name' => 'Steam', 'slug' => 'steam']);

        $this->product = GiftCardCategory::create([
            'name'             => 'Steam Wallet',
            'slug'             => 'steam-wallet',
            'main_category_id' => $brand->id,
        ]);
    });

    it('creates a card under the product named by its slug', function () {
        $path = importFixture(
            [
                'gift_card_category_slug', 'name', 'slug', 'denomination', 'denomination_currency',
                'denomination_bdt', 'buy_price_bdt', 'price_bdt', 'compare_at_price_bdt',
                'min_quantity', 'max_quantity', 'fulfilment_type', 'price_watch_enabled',
            ],
            [['steam-wallet', 'Steam Wallet $10', 'steam-wallet-10', '10', 'USD', '1200', '1150', '1250', '1400', '1', '5', 'manual', 'no']],
        );

        $result = (new GiftCardImport())->import($path);

        expect($result->created)->toBe(1);

        $card = GiftCard::where('slug', 'steam-wallet-10')->first();

        expect($card->category_id)->toBe($this->product->id)
            ->and((float) $card->denomination)->toBe(10.0)
            ->and((float) $card->price_bdt)->toBe(1250.0)
            ->and((float) $card->compare_at_price_bdt)->toBe(1400.0)
            ->and($card->max_quantity)->toBe(5)
            ->and($card->fulfilment_type)->toBe(GiftCard::FULFILMENT_MANUAL)
            ->and($card->price_watch_enabled)->toBeFalse()
            ->and($card->is_active)->toBeFalse();
    });

    it('falls back to USD, a code pool and the default quantities', function () {
        $path = importFixture(
            ['gift_card_category_slug', 'name', 'slug', 'denomination', 'denomination_bdt', 'price_bdt'],
            [['steam-wallet', 'Steam Wallet $5', 'steam-wallet-5', '5', '600', '650']],
        );

        (new GiftCardImport())->import($path);

        $card = GiftCard::where('slug', 'steam-wallet-5')->first();

        expect($card->denomination_currency)->toBe('USD')
            ->and($card->fulfilment_type)->toBe(GiftCard::FULFILMENT_CODE_POOL)
            ->and($card->min_quantity)->toBe(1)
            ->and($card->max_quantity)->toBe(10)
            ->and($card->price_watch_enabled)->toBeTrue();
    });

    it('names the rows whose category is missing, and imports the rest', function () {
        $path = importFixture(
            ['gift_card_category_slug', 'name', 'slug', 'denomination', 'denomination_bdt', 'price_bdt'],
            [
                ['steam-wallet', 'Steam Wallet $10', 'steam-wallet-10', '10', '1200', '1250'],
                ['play-credit', 'Play Credit 500', 'play-credit-500', '500', '600', '650'],
            ],
        );

        $result = (new GiftCardImport())->import($path);

        expect($result->created)->toBe(1)
            ->and($result->skipped[3])->toContain('play-credit')
            ->and(GiftCard::count())->toBe(1);
    });

    it('refuses a row with no price', function () {
        $path = importFixture(
            ['gift_card_category_slug', 'name', 'slug', 'denomination', 'denomination_bdt', 'price_bdt'],
            [['steam-wallet', 'Steam Wallet $10', 'steam-wallet-10', '10', '1200', '']],
        );

        expect((new GiftCardImport())->import($path)->skipped)->toHaveKey(2)
            ->and(GiftCard::count())->toBe(0);
    });
});

describe('the admin screens', function () {
    beforeEach(function () {
        adminPastTwoFactor();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');
    });

    it('offers the import on each catalog list', function (string $page) {
        Livewire::test($page)->assertActionExists('importSpreadsheet');
    })->with([
        MainCategoryResource\Pages\ListMainCategories::class,
        GiftCardCategoryResource\Pages\ListGiftCardCategories::class,
        GiftCardResource\Pages\ListGiftCards::class,
    ]);

    it('imports the uploaded file and leaves nothing behind in storage', function () {
        $path = importFixture(['name', 'slug'], [['Steam', 'steam']]);

        Storage::disk('local')->put('imports/brands.xlsx', file_get_contents($path));

        Livewire::test(MainCategoryResource\Pages\ListMainCategories::class)
            ->callAction('importSpreadsheet', ['file' => ['imports/brands.xlsx']])
            ->assertHasNoActionErrors();

        expect(MainCategory::where('slug', 'steam')->exists())->toBeTrue()
            ->and(Storage::disk('local')->exists('imports/brands.xlsx'))->toBeFalse();
    });

    it('hands out the sample workbook from inside the import modal', function () {
        Livewire::test(MainCategoryResource\Pages\ListMainCategories::class)
            ->mountAction('importSpreadsheet')
            // The sample has no modal of its own, so it runs and unmounts on
            // the spot -- call it rather than asserting it stays mounted.
            ->call('mountAction', 'downloadTemplate')
            ->assertFileDownloaded('brands-import-template.xlsx');
    });

    it('switches a batch on from the list', function () {
        $brand = MainCategory::create(['name' => 'Steam', 'slug' => 'steam', 'is_active' => false]);

        Livewire::test(MainCategoryResource\Pages\ListMainCategories::class)
            ->callTableBulkAction('activate', [$brand]);

        expect($brand->fresh()->is_active)->toBeTrue();
    });
});
