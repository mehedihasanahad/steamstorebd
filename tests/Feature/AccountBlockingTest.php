<?php

/**
 * Keeping throwaway accounts out, and shutting down the ones already in.
 *
 * Two halves that have to hold together. Refusing a disposable address at the
 * sign-up form is only worth something if the same address cannot be switched
 * in afterwards, and blocking an account is only worth something if the
 * session it already has dies with it -- otherwise a block is a note in the
 * database that takes effect in two hours.
 */

use App\Models\BlockedEmailDomain;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/**
 * firstOrCreate, not create: the seed migration ships euploading.com and the
 * rest of the known list, so it is already there when a test asks for it.
 * That is the real behaviour and the tests should run against it.
 */
function throwawayDomain(string $domain = 'euploading.com'): BlockedEmailDomain
{
    return BlockedEmailDomain::firstOrCreate(['domain' => $domain]);
}

/** A domain the seed list does not ship, for testing the list itself. */
const UNSEEDED_DOMAIN = 'throwaway-example.test';

describe('the blocked-domain list', function () {
    it('matches the domain it was given', function () {
        throwawayDomain();

        expect(BlockedEmailDomain::blocks('u15tfqlwcxw@euploading.com'))->toBeTrue();
    });

    it('matches a subdomain of it, which is how these providers hand out addresses', function () {
        throwawayDomain('mailinator.com');

        expect(BlockedEmailDomain::blocks('qa@mail.mailinator.com'))->toBeTrue();
    });

    it('does not match a domain that merely ends in the same letters', function () {
        throwawayDomain('mail.com');

        expect(BlockedEmailDomain::blocks('someone@notmail.com'))->toBeFalse();
    });

    it('leaves ordinary addresses alone', function () {
        throwawayDomain();

        expect(BlockedEmailDomain::blocks('customer@gmail.com'))->toBeFalse();
        expect(BlockedEmailDomain::blocks('staff@brainstation-23.com'))->toBeFalse();
    });

    it('tidies whatever an admin pastes into the field', function () {
        expect(BlockedEmailDomain::make(['domain' => '  @Mailinator.COM '])->domain)->toBe('mailinator.com');
        expect(BlockedEmailDomain::make(['domain' => 'https://yopmail.com/'])->domain)->toBe('yopmail.com');
        expect(BlockedEmailDomain::make(['domain' => 'qa@Temp-Mail.ORG'])->domain)->toBe('temp-mail.org');
    });

    it('takes effect without waiting for a cache to expire', function () {
        expect(BlockedEmailDomain::blocks('x@' . UNSEEDED_DOMAIN))->toBeFalse();

        throwawayDomain(UNSEEDED_DOMAIN);

        expect(BlockedEmailDomain::blocks('x@' . UNSEEDED_DOMAIN))->toBeTrue();
    });

    it('stops blocking the moment the row is deleted', function () {
        $row = throwawayDomain(UNSEEDED_DOMAIN);
        expect(BlockedEmailDomain::blocks('x@' . UNSEEDED_DOMAIN))->toBeTrue();

        $row->delete();

        expect(BlockedEmailDomain::blocks('x@' . UNSEEDED_DOMAIN))->toBeFalse();
    });

    it('ships a starting list, so the feature works the minute it deploys', function () {
        expect(BlockedEmailDomain::count())->toBeGreaterThan(20);
        expect(BlockedEmailDomain::blocks('x@euploading.com'))->toBeTrue();
    });
});

describe('opening an account', function () {
    function signUp(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'Test Buyer',
            'email'                 => 'u15tfqlwcxw@euploading.com',
            'password'              => 'Str0ng!Passw0rd',
            'password_confirmation' => 'Str0ng!Passw0rd',
        ], $overrides);
    }

    it('is refused at a disposable domain', function () {
        throwawayDomain();

        $this->post('/register', signUp())->assertSessionHasErrors('email');

        expect(User::where('email', 'u15tfqlwcxw@euploading.com')->exists())->toBeFalse();
        $this->assertGuest();
    });

    it('is refused at a subdomain of one', function () {
        throwawayDomain();

        $this->post('/register', signUp(['email' => 'qa@mx.euploading.com']))
            ->assertSessionHasErrors('email');

        expect(User::count())->toBe(0);
    });

    it('still works for an ordinary address', function () {
        throwawayDomain();

        $this->post('/register', signUp(['email' => 'rahim@gmail.com']))->assertRedirect();

        expect(User::where('email', 'rahim@gmail.com')->exists())->toBeTrue();
    });

    /*
     * The gap that makes the sign-up check worth having: without this, you
     * register with gmail and move to a throwaway address the next minute.
     */
    it('cannot be moved to a disposable address afterwards', function () {
        throwawayDomain();
        $user = User::factory()->create(['email' => 'rahim@gmail.com']);

        $this->actingAs($user)
            ->patch('/profile', ['name' => 'Rahim', 'email' => 'qa@euploading.com'])
            ->assertSessionHasErrors('email');

        expect($user->fresh()->email)->toBe('rahim@gmail.com');
    });

    it('refuses a reseller application from one too', function () {
        throwawayDomain();
        \App\Models\SiteSetting::set('reseller_program_enabled', '1');

        $this->post('/reseller', [
            'name'             => 'QA',
            'email'            => 'qa@euploading.com',
            'phone'            => '01712345678',
            'whatsapp_number'  => '01812345678',
            'selling_platform' => 'facebook_page',
            'gift_card_types'  => ['steam'],
        ])->assertSessionHasErrors('email');

        expect(\App\Models\ResellerApplication::count())->toBe(0);
    });
});

describe('a blocked account', function () {
    it('cannot sign in, and is told why', function () {
        $user = User::factory()->create(['email' => 'spam@example.com', 'password' => 'Str0ng!Passw0rd']);
        $user->block('Fake orders');

        $this->post('/login', ['email' => 'spam@example.com', 'password' => 'Str0ng!Passw0rd'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    });

    /*
     * The one that makes a block real. Blocking somebody who is signed in has
     * to end that session on their very next request, not whenever the cookie
     * happens to lapse.
     */
    it('loses the session it already had, on the next request', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/favourites')->assertSuccessful();

        $user->block('Chargeback');

        $this->get('/favourites')->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('is turned away from an endpoint that answers in JSON', function () {
        $user = User::factory()->create();
        $user->block();

        $this->actingAs($user)
            ->postJson('/cart/update-selection', ['key' => '1', 'selected' => true])
            ->assertForbidden();
    });

    it('cannot ask for a password-reset link to get back in with', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'spam@example.com']);
        $user->block();

        $this->post('/forgot-password', ['email' => 'spam@example.com'])
            ->assertSessionHasErrors('email');

        Notification::assertNothingSent();
    });

    it('still lets an ordinary customer reset theirs', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'rahim@gmail.com']);

        $this->post('/forgot-password', ['email' => 'rahim@gmail.com'])->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPassword::class);
    });

    it('loses the admin panel, even if it is an admin', function () {
        $admin = User::factory()->create(['is_admin' => true]);

        expect($admin->canAccessPanel(app(\Filament\Panel::class)))->toBeTrue();

        $admin->block('Compromised');

        expect($admin->fresh()->canAccessPanel(app(\Filament\Panel::class)))->toBeFalse();
    });

    it('records who blocked it, when, and why', function () {
        $admin = User::factory()->create(['is_admin' => true]);
        $user  = User::factory()->create();

        $user->block('Disposable e-mail', $admin);

        expect($user->fresh())
            ->isBlocked()->toBeTrue()
            ->blocked_reason->toBe('Disposable e-mail')
            ->blocked_by_admin_id->toBe($admin->id);
    });

    it('can sign in again once unblocked', function () {
        $user = User::factory()->create(['email' => 'rahim@gmail.com', 'password' => 'Str0ng!Passw0rd']);
        $user->block('Mistake');
        $user->unblock();

        $this->post('/login', ['email' => 'rahim@gmail.com', 'password' => 'Str0ng!Passw0rd'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticated();
    });

    it('is not blocked by default, so nobody is caught by the migration', function () {
        expect(User::factory()->create()->isBlocked())->toBeFalse();
    });

    /* Guarded like is_admin: a request may not set this. */
    it('cannot be unblocked through the profile form', function () {
        $user = User::factory()->create(['email' => 'rahim@gmail.com']);
        $user->block('Fake orders');

        $this->actingAs($user)->patch('/profile', [
            'name'       => 'Rahim',
            'email'      => 'rahim@gmail.com',
            'blocked_at' => null,
        ]);

        expect($user->fresh()->isBlocked())->toBeTrue();
    });
});

describe('an ordinary customer', function () {
    it('is untouched by any of this', function () {
        throwawayDomain();
        $user = User::factory()->create(['email' => 'rahim@gmail.com']);

        $this->actingAs($user)->get('/favourites')->assertSuccessful();
        $this->get('/')->assertSuccessful();

        $this->patch('/profile', ['name' => 'Rahim Uddin', 'email' => 'rahim@gmail.com'])
            ->assertSessionHasNoErrors();

        expect($user->fresh()->name)->toBe('Rahim Uddin');
    });
});

describe('the admin screens', function () {
    beforeEach(function () {
        // Past the authenticator gate: these are tests about the blocking
        // screens, not about the gate in front of them.
        $this->admin = adminPastTwoFactor();
    });

    it('lists accounts', function () {
        User::factory()->create(['name' => 'Test Buyer', 'email' => 'qa@euploading.com']);

        $this->get('/admin/users')->assertSuccessful()->assertSee('Test Buyer');
    });

    it('lists the blocked domains', function () {
        $this->get('/admin/blocked-email-domains')->assertSuccessful()->assertSee('euploading.com');
    });

    it('opens the form for adding one', function () {
        $this->get('/admin/blocked-email-domains/create')->assertSuccessful();
    });

    it('blocks a customer from the table action', function () {
        $customer = User::factory()->create();

        Livewire\Livewire::test(\App\Filament\Resources\UserResource\Pages\ListUsers::class)
            ->callTableAction('block', $customer, ['reason' => 'Fake orders']);

        expect($customer->fresh())
            ->isBlocked()->toBeTrue()
            ->blocked_reason->toBe('Fake orders')
            ->blocked_by_admin_id->toBe($this->admin->id);
    });

    it('unblocks from the table action', function () {
        $customer = User::factory()->create();
        $customer->block('Mistake', $this->admin);

        Livewire\Livewire::test(\App\Filament\Resources\UserResource\Pages\ListUsers::class)
            ->callTableAction('unblock', $customer);

        expect($customer->fresh()->isBlocked())->toBeFalse();
    });

    /* Guard rails: the screen must not be a way to lock the real admins out. */
    it('offers no block button for your own account', function () {
        Livewire\Livewire::test(\App\Filament\Resources\UserResource\Pages\ListUsers::class)
            ->assertTableActionHidden('block', $this->admin);
    });

    it('offers no block button for another admin', function () {
        $colleague = User::factory()->create(['is_admin' => true]);

        Livewire\Livewire::test(\App\Filament\Resources\UserResource\Pages\ListUsers::class)
            ->assertTableActionHidden('block', $colleague);
    });

    it('does not let the screen create accounts', function () {
        expect(\App\Filament\Resources\UserResource::canCreate())->toBeFalse();
    });
});
