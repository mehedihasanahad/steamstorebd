<?php

/**
 * The injection surfaces, and what each one refuses.
 *
 * Three families, each with its own entry point:
 *
 *  - SQL. Every value on the site reaches the database through a binding, so
 *    these tests go after the places a *structure* is chosen instead: the
 *    campaign audience builder, which takes a column and an operator from a
 *    stored filter tree, and the catalogue search, which builds a LIKE.
 *
 *  - Mass assignment. The two columns that must never be settable from a
 *    request are the admin flag and the wallet balance.
 *
 *  - Uploads. A file is only dangerous if the server will run it, and that
 *    turns on the name it is stored under rather than the name it arrived as.
 */

use App\Models\GiftCardCategory;
use App\Models\User;
use App\Support\Campaigns\AudienceSchema;
use App\Support\Campaigns\RuleCompiler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

describe('the campaign audience builder', function () {
    /** The compiled SQL for one filter tree, which is what these assert against. */
    function audienceSql(array $tree): string
    {
        $schema = new AudienceSchema(\App\Models\EmailCampaign::AUDIENCE_BUYERS);
        $query  = $schema->baseQuery();

        (new RuleCompiler)->apply($query, $tree, $schema);

        return $query->toSql();
    }

    /** One condition wrapped as the filter tree the admin form stores. */
    function audienceFilter(array $data): array
    {
        return ['match' => 'all', 'rules' => [['type' => 'condition', 'data' => $data]]];
    }

    it('compiles a legitimate rule', function () {
        $sql = audienceSql(audienceFilter([
            'field' => 'total_spent', 'operator' => '>=', 'value_number' => 500,
        ]));

        expect($sql)->toContain('total_spent');
    });

    /*
     * A column name cannot be a binding -- it is spliced into the SQL. So the
     * defence has to be that an unknown field is not a column at all: the
     * schema lookup misses and the rule contributes nothing.
     */
    it('ignores a field name that is not in the schema', function () {
        $clean = audienceSql(audienceFilter([
            'field' => 'total_spent', 'operator' => '>=', 'value_number' => 1,
        ]));

        $injected = audienceSql(audienceFilter([
            'field'        => 'total_spent) or 1=1 --',
            'operator'     => '>=',
            'value_number' => 1,
        ]));

        expect($injected)
            ->not->toContain('1=1')
            ->not->toContain('--')
            ->not->toBe($clean);
    });

    /* An operator is spliced in too, and is checked the same way. */
    it('ignores an operator that is not in the field\'s own list', function () {
        $sql = audienceSql(audienceFilter([
            'field'        => 'total_spent',
            'operator'     => '= 1 or 1=1 --',
            'value_number' => 1,
        ]));

        expect($sql)->not->toContain('1=1')->not->toContain('--');
    });

    it('carries a value as a binding, never as text in the SQL', function () {
        $schema = new AudienceSchema(\App\Models\EmailCampaign::AUDIENCE_BUYERS);
        $query  = $schema->baseQuery();

        (new RuleCompiler)->apply($query, audienceFilter([
            'field' => 'total_spent', 'operator' => '>=', 'value_number' => "1 or 1=1",
        ]), $schema);

        expect($query->toSql())->not->toContain('1=1');
        expect($query->getBindings())->toContain('1 or 1=1');
    });

    it('drops a rule whose field is missing rather than matching everyone', function () {
        $narrowed = audienceSql(audienceFilter([
            'field' => 'total_spent', 'operator' => '>=', 'value_number' => 1,
        ]));

        expect(audienceSql(audienceFilter(['operator' => '>=', 'value_number' => 1])))
            ->not->toBe($narrowed);
    });
});

describe('catalogue search', function () {
    it('finds a product by name', function () {
        seoProduct(seoBrand(), ['name' => 'Steam Wallet']);
        seoCard(GiftCardCategory::first(), [], 1);

        $this->get('/search?q=Steam')->assertSuccessful()->assertSee('Steam Wallet');
    });

    it('treats a quote-and-comment payload as a search term, not as SQL', function () {
        seoProduct(seoBrand(), ['name' => 'Steam Wallet']);
        seoCard(GiftCardCategory::first(), [], 1);

        // If this were concatenated the query would error or return everything.
        $this->get("/search?q=" . urlencode("' OR 1=1 --"))
            ->assertSuccessful()
            ->assertDontSee('Steam Wallet');
    });

    it('treats LIKE wildcards as characters the shopper typed', function () {
        seoProduct(seoBrand(), ['name' => 'Steam Wallet']);
        seoCard(GiftCardCategory::first(), [], 1);

        // A bare % would otherwise match every product on the site.
        $this->get('/search?q=' . urlencode('%%'))
            ->assertSuccessful()
            ->assertDontSee('Steam Wallet');
    });

    it('logs the term as a bound parameter', function () {
        DB::enableQueryLog();

        app(\App\Services\CatalogSearch::class)->products("' OR 1=1 --");

        $sql = collect(DB::getQueryLog())->pluck('query')->implode(' ');

        expect($sql)->not->toContain('OR 1=1');
    });
});

describe('mass assignment', function () {
    it('will not make a shopper an admin through the profile form', function () {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)->patch('/profile', [
            'name'     => 'Rahim',
            'email'    => 'rahim@example.com',
            'is_admin' => 1,
        ]);

        expect($user->fresh()->is_admin)->toBeFalse();
    });

    it('will not top up a wallet through the profile form', function () {
        $user = User::factory()->create(['wallet_balance' => 0]);

        $this->actingAs($user)->patch('/profile', [
            'name'           => 'Rahim',
            'email'          => 'rahim@example.com',
            'wallet_balance' => 99999,
        ]);

        expect((float) $user->fresh()->wallet_balance)->toBe(0.0);
    });

    it('will not make a new sign-up an admin', function () {
        $this->post('/register', [
            'name'                  => 'Rahim',
            'email'                 => 'rahim@example.com',
            'password'              => 'Str0ng!Passw0rd',
            'password_confirmation' => 'Str0ng!Passw0rd',
            'is_admin'              => 1,
            'wallet_balance'        => 5000,
        ]);

        $user = User::where('email', 'rahim@example.com')->first();

        expect($user)->not->toBeNull();
        expect($user->is_admin)->toBeFalse();
        expect((float) $user->wallet_balance)->toBe(0.0);
    });

    /*
     * The guard is on mass assignment only. The referral and withdrawal code
     * moves the balance by assigning the attribute, which has to keep working
     * -- a guard that silently turned every wallet write into a no-op would
     * be the worse bug.
     */
    it('still lets the application itself move a balance', function () {
        $user = User::factory()->create(['wallet_balance' => 0]);

        $user->wallet_balance = 250;
        $user->save();

        expect((float) $user->fresh()->wallet_balance)->toBe(250.0);
    });

    it('still lets a seeder grant the admin flag deliberately', function () {
        $user = User::factory()->create(['is_admin' => false]);

        $user->forceFill(['is_admin' => true])->save();

        expect($user->fresh()->is_admin)->toBeTrue();
    });
});

describe('an uploaded file', function () {
    /** A real GIF header followed by PHP: valid image, executable if ever run. */
    function gifPhpPolyglot(string $clientName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'poly');
        file_put_contents($path, "GIF89a<?php echo 'pwned'; ?>");

        return new UploadedFile($path, $clientName, 'image/jpeg', null, true);
    }

    /*
     * The important one. The payload passes the image rule, because it really
     * is a GIF. What stops it is that the stored name comes from the content
     * the server detected, so the .php the client asked for is discarded.
     */
    it('is stored under a name the server chose, not the one it arrived as', function () {
        $stored = gifPhpPolyglot('shell.php.jpg')->hashName();

        expect($stored)
            ->toEndWith('.gif')
            ->not->toContain('shell')
            ->not->toContain('.php');
    });

    it('takes its extension from the detected type, not the claimed one', function () {
        // The client swore this was a JPEG; the bytes say GIF.
        expect(gifPhpPolyglot('x.jpg')->hashName())->toEndWith('.gif');
    });

    it('rejects a file that is not an image at all', function () {
        $path = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($path, "<?php echo 'pwned'; ?>");

        $file = new UploadedFile($path, 'shell.jpg', 'image/jpeg', null, true);

        expect(validator(['screenshot' => $file], ['screenshot' => ['image']])->passes())
            ->toBeFalse();
    });
});
