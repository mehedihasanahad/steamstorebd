<?php

/**
 * The authenticator gate on the admin panel.
 *
 * The thing being tested is not "does a TOTP library work" -- it does -- but
 * whether a password alone can still reach anything behind /admin. So most of
 * what is here is about the gate: who meets it, what it does to each state,
 * and the handful of doors that have to stay open through it (logout, the
 * setup page, the challenge itself).
 *
 * The secret is a fixed one from UserFactory so these tests can work out the
 * code the admin's phone would be showing at this instant.
 */

use App\Filament\Pages\TwoFactorChallenge;
use App\Filament\Pages\TwoFactorSetup;
use App\Models\User;
use App\Services\TwoFactor\TwoFactorAuthenticator;
use App\Services\TwoFactor\TwoFactorSession;
use Database\Factories\UserFactory;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/** The six digits the admin's app is showing right now. */
function currentCode(string $secret = UserFactory::TEST_SECRET): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

describe('who the gate applies to', function () {
    it('sends an admin with no authenticator to the setup page', function () {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin')->assertRedirect(TwoFactorSetup::getUrl());
    });

    it('sends an enrolled admin to the challenge before anything else', function () {
        $this->actingAs(User::factory()->withAuthenticator()->create());

        $this->get('/admin/users')->assertRedirect(TwoFactorChallenge::getUrl());
    });

    it('lets an admin who has answered the challenge through', function () {
        adminPastTwoFactor();

        $this->get('/admin/users')->assertSuccessful();
    });

    it('leaves shoppers alone: the gate is on the panel, not the shop', function () {
        $shopper = User::factory()->create();

        expect($shopper->requiresTwoFactor())->toBeFalse();

        $this->actingAs($shopper)->get('/')->assertSuccessful();
    });

    it('does not stand between a guest and the login form', function () {
        $this->get('/admin/login')->assertSuccessful();
    });
});

describe('the gate has no way round it', function () {
    beforeEach(function () {
        $this->admin = User::factory()->withAuthenticator()->create();
        $this->actingAs($this->admin);
    });

    /*
     * The point of the three below: a deep link, a resource page and the
     * dashboard are all the same door. If any one of them answered 200 here,
     * the password would still be the only thing guarding the panel.
     */
    it('blocks the dashboard', function () {
        $this->get('/admin')->assertRedirect(TwoFactorChallenge::getUrl());
    });

    it('blocks a resource list', function () {
        $this->get('/admin/users')->assertRedirect(TwoFactorChallenge::getUrl());
    });

    it('blocks a create form', function () {
        $this->get('/admin/blocked-email-domains/create')->assertRedirect(TwoFactorChallenge::getUrl());
    });

    it('still lets them sign out, so nobody is stranded on the challenge', function () {
        $this->post(Filament::getLogoutUrl())->assertRedirect();

        expect(auth()->check())->toBeFalse();
    });

    it('will not let a stolen password pair a new phone from the setup page', function () {
        // The setup page is exempt from the gate so a new admin can enrol.
        // Once there is an authenticator to answer for, that exemption has to
        // stop being a way in.
        $this->get(TwoFactorSetup::getUrl())->assertRedirect(TwoFactorChallenge::getUrl());
    });
});

describe('enrolling', function () {
    beforeEach(function () {
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    });

    it('offers a QR code and the key to type by hand', function () {
        Livewire::test(TwoFactorSetup::class)
            ->assertOk()
            ->assertSee('<svg', escape: false)
            ->assertSee(app(TwoFactorAuthenticator::class)->formatSecretForDisplay(
                TwoFactorSession::pendingSecret(),
            ));
    });

    it('holds the secret in the session until a code proves the phone has it', function () {
        Livewire::test(TwoFactorSetup::class);

        expect(TwoFactorSession::pendingSecret())->not->toBeNull()
            ->and($this->admin->fresh()->two_factor_secret)->toBeNull()
            ->and($this->admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
    });

    it('turns it on once the code checks out, and hands over recovery codes', function () {
        $page = Livewire::test(TwoFactorSetup::class);
        $secret = TwoFactorSession::pendingSecret();

        $page->fillForm(['code' => currentCode($secret)])
            ->call('confirm')
            ->assertHasNoFormErrors()
            ->assertSet('step', TwoFactorSetup::STEP_RECOVERY);

        $admin = $this->admin->fresh();

        expect($admin->hasTwoFactorEnabled())->toBeTrue()
            ->and($admin->two_factor_secret)->toBe($secret)
            ->and($admin->twoFactorRecoveryCodes())->toHaveCount(TwoFactorAuthenticator::RECOVERY_CODE_COUNT);
    });

    it('counts the first code as this session\'s challenge, rather than asking twice', function () {
        $page = Livewire::test(TwoFactorSetup::class);

        $page->fillForm(['code' => currentCode(TwoFactorSession::pendingSecret())])->call('confirm');

        expect(TwoFactorSession::hasPassed($this->admin->fresh()))->toBeTrue();
    });

    it('refuses a wrong code and leaves the account unenrolled', function () {
        Livewire::test(TwoFactorSetup::class)
            ->fillForm(['code' => '000000'])
            ->call('confirm')
            ->assertHasFormErrors(['code']);

        expect($this->admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
    });

    it('leaves nothing behind when an enrolment is abandoned', function () {
        Livewire::test(TwoFactorSetup::class);

        // They close the tab. Nothing was written to the account, so the next
        // visit starts clean rather than locking them out with a secret no
        // phone holds.
        expect($this->admin->fresh()->two_factor_secret)->toBeNull();
    });
});

describe('the two screens render as real pages', function () {
    /*
     * Livewire tests exercise the component but not the layout around it.
     * These two walk in through the front door, which is where a broken
     * layout or a missing Blade component would actually show up.
     */
    it('draws the setup page for an admin who has to enrol', function () {
        $this->actingAs(User::factory()->admin()->create());

        $this->get(TwoFactorSetup::getUrl())
            ->assertSuccessful()
            ->assertSee('Set up your authenticator')
            ->assertSee('<svg', escape: false);
    });

    it('draws the challenge for an admin who has not answered it', function () {
        $this->actingAs(User::factory()->withAuthenticator()->create());

        $this->get(TwoFactorChallenge::getUrl())
            ->assertSuccessful()
            ->assertSee('Enter your code')
            ->assertSee('Sign out');
    });

    it('keeps the setup page out of the navigation of anyone who is not an admin', function () {
        $this->actingAs(User::factory()->create());

        expect(TwoFactorSetup::canAccess())->toBeFalse();
    });
});

describe('the challenge', function () {
    beforeEach(function () {
        $this->admin = User::factory()->withAuthenticator()->create();
        $this->actingAs($this->admin);
    });

    it('lets the right code through and sends them into the panel', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => currentCode()])
            ->call('submit')
            ->assertHasNoFormErrors()
            ->assertRedirect(Filament::getUrl());

        expect(TwoFactorSession::hasPassed($this->admin))->toBeTrue();
    });

    it('accepts the code with the space the app puts in it', function () {
        $code = currentCode();

        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => substr($code, 0, 3) . ' ' . substr($code, 3)])
            ->call('submit')
            ->assertHasNoFormErrors();
    });

    it('refuses a wrong code', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => '123456'])
            ->call('submit')
            ->assertHasFormErrors(['code']);

        expect(TwoFactorSession::hasPassed($this->admin))->toBeFalse();
    });

    it('refuses the same code twice, so a glimpsed code dies with its use', function () {
        $code = currentCode();

        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => $code])
            ->call('submit')
            ->assertHasNoFormErrors();

        TwoFactorSession::forget();

        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => $code])
            ->call('submit')
            ->assertHasFormErrors(['code']);
    });

    it('stops guessing after five tries in a minute', function () {
        RateLimiter::clear('two-factor:challenge:' . $this->admin->id . '|127.0.0.1');

        foreach (range(1, 5) as $attempt) {
            Livewire::test(TwoFactorChallenge::class)
                ->fillForm(['code' => '000000'])
                ->call('submit')
                ->assertHasFormErrors(['code']);
        }

        // The sixth is refused before the code is even looked at -- a right
        // one would not get through either.
        Livewire::test(TwoFactorChallenge::class)
            ->fillForm(['code' => currentCode()])
            ->call('submit')
            ->assertHasFormErrors(['code']);

        expect(TwoFactorSession::hasPassed($this->admin))->toBeFalse();
    });

    it('does not ask again once it has been answered on this session', function () {
        TwoFactorSession::markPassed($this->admin);

        $this->get(TwoFactorChallenge::getUrl())->assertRedirect(Filament::getUrl());
    });
});

describe('recovery codes', function () {
    beforeEach(function () {
        $this->admin = User::factory()->withAuthenticator()->create();
        $this->actingAs($this->admin);
    });

    it('lets one through when the phone is gone', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->set('usingRecoveryCode', true)
            ->fillForm(['code' => UserFactory::TEST_RECOVERY_CODES[0]])
            ->call('submit')
            ->assertHasNoFormErrors();

        expect(TwoFactorSession::hasPassed($this->admin))->toBeTrue();
    });

    it('spends it: the same code does not work twice', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->set('usingRecoveryCode', true)
            ->fillForm(['code' => UserFactory::TEST_RECOVERY_CODES[0]])
            ->call('submit');

        expect($this->admin->fresh()->twoFactorRecoveryCodes())
            ->toHaveCount(count(UserFactory::TEST_RECOVERY_CODES) - 1)
            ->not->toContain(UserFactory::TEST_RECOVERY_CODES[0]);

        TwoFactorSession::forget();

        Livewire::test(TwoFactorChallenge::class)
            ->set('usingRecoveryCode', true)
            ->fillForm(['code' => UserFactory::TEST_RECOVERY_CODES[0]])
            ->call('submit')
            ->assertHasFormErrors(['code']);
    });

    it('is not case-sensitive about how it was written down', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->set('usingRecoveryCode', true)
            ->fillForm(['code' => strtolower(UserFactory::TEST_RECOVERY_CODES[1])])
            ->call('submit')
            ->assertHasNoFormErrors();
    });

    it('refuses one that is not on the list', function () {
        Livewire::test(TwoFactorChallenge::class)
            ->set('usingRecoveryCode', true)
            ->fillForm(['code' => 'ZZZZZZZZ-ZZZZZZZZ'])
            ->call('submit')
            ->assertHasFormErrors(['code']);
    });
});

describe('managing it afterwards', function () {
    beforeEach(function () {
        $this->admin = adminPastTwoFactor();
    });

    it('shows the state of the account rather than the QR again', function () {
        Livewire::test(TwoFactorSetup::class)
            ->assertOk()
            ->assertSet('step', TwoFactorSetup::STEP_MANAGE)
            ->assertSee('Your authenticator')
            ->assertSee('unused recovery');
    });

    it('issues a new set of recovery codes behind the password', function () {
        $before = $this->admin->twoFactorRecoveryCodes();

        Livewire::test(TwoFactorSetup::class)
            ->callAction('regenerateRecoveryCodes', ['password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertSet('step', TwoFactorSetup::STEP_RECOVERY);

        expect($this->admin->fresh()->twoFactorRecoveryCodes())
            ->toHaveCount(TwoFactorAuthenticator::RECOVERY_CODE_COUNT)
            ->not->toEqual($before);
    });

    it('will not issue them to somebody who cannot type the password', function () {
        Livewire::test(TwoFactorSetup::class)
            ->callAction('regenerateRecoveryCodes', ['password' => 'not-the-password'])
            ->assertHasActionErrors(['password']);

        expect($this->admin->fresh()->twoFactorRecoveryCodes())
            ->toEqual(UserFactory::TEST_RECOVERY_CODES);
    });

    /*
     * Pairing a new phone keeps the old one working until the new code is
     * confirmed, so an admin who starts this and walks away is not locked
     * out of their own panel.
     */
    it('keeps the old phone working until a new one is confirmed', function () {
        Livewire::test(TwoFactorSetup::class)
            ->callAction('reenrol', ['password' => 'password'])
            ->assertSet('step', TwoFactorSetup::STEP_ENROL);

        expect($this->admin->fresh()->two_factor_secret)->toBe(UserFactory::TEST_SECRET);
    });

    it('switches to the new phone once its code is confirmed', function () {
        $page = Livewire::test(TwoFactorSetup::class)
            ->callAction('reenrol', ['password' => 'password']);

        $newSecret = TwoFactorSession::pendingSecret();

        $page->fillForm(['code' => currentCode($newSecret)])
            ->call('confirm')
            ->assertHasNoFormErrors();

        expect($this->admin->fresh()->two_factor_secret)
            ->toBe($newSecret)
            ->not->toBe(UserFactory::TEST_SECRET);
    });
});

describe('what is stored', function () {
    it('keeps the secret and the codes as ciphertext', function () {
        $admin = User::factory()->withAuthenticator()->create();

        $row = DB::table('users')->where('id', $admin->id)->first();

        // The readable values come back through the cast, and only through it.
        expect($row->two_factor_secret)->not->toContain(UserFactory::TEST_SECRET)
            ->and($row->two_factor_recovery_codes)->not->toContain(UserFactory::TEST_RECOVERY_CODES[0])
            ->and($admin->fresh()->two_factor_secret)->toBe(UserFactory::TEST_SECRET);
    });

    it('does not hand the secret to anything that serialises the user', function () {
        $admin = User::factory()->withAuthenticator()->create();

        expect(array_keys($admin->toArray()))
            ->not->toContain('two_factor_secret')
            ->not->toContain('two_factor_recovery_codes');
    });

    it('will not take an admin flag or a secret from mass assignment', function () {
        $user = User::factory()->create();

        $user->fill([
            'name'              => 'Still Theirs',
            'is_admin'          => true,
            'two_factor_secret' => 'NOTTHEIRSTOSET',
        ]);

        expect($user->is_admin)->toBeFalsy()
            ->and($user->two_factor_secret)->toBeNull();
    });
});

describe('the lost-everything path', function () {
    it('clears an authenticator from the command line', function () {
        $admin = User::factory()->withAuthenticator()->create(['email' => 'boss@steamstorebd.com']);

        $this->artisan('admin:two-factor-reset', ['email' => 'boss@steamstorebd.com', '--force' => true])
            ->assertSuccessful();

        expect($admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
    });

    it('refuses an address that is not an admin', function () {
        User::factory()->create(['email' => 'shopper@example.com']);

        $this->artisan('admin:two-factor-reset', ['email' => 'shopper@example.com', '--force' => true])
            ->assertFailed();
    });

    it('leaves the account able to enrol again rather than locked out', function () {
        $admin = User::factory()->withAuthenticator()->create(['email' => 'boss@steamstorebd.com']);

        $this->artisan('admin:two-factor-reset', ['email' => 'boss@steamstorebd.com', '--force' => true]);

        $this->actingAs($admin->fresh());

        $this->get('/admin')->assertRedirect(TwoFactorSetup::getUrl());
    });
});

describe('the authenticator itself', function () {
    it('accepts the code the app is showing', function () {
        $authenticator = app(TwoFactorAuthenticator::class);
        $secret = $authenticator->generateSecret();

        expect($authenticator->verify($secret, currentCode($secret)))->toBeInt();
    });

    it('refuses a code from a different secret', function () {
        $authenticator = app(TwoFactorAuthenticator::class);

        expect($authenticator->verify($authenticator->generateSecret(), currentCode()))->toBeNull();
    });

    it('refuses malformed input without blowing up', function () {
        $authenticator = app(TwoFactorAuthenticator::class);
        $secret = $authenticator->generateSecret();

        expect($authenticator->verify($secret, ''))->toBeNull()
            ->and($authenticator->verify($secret, 'abcdef'))->toBeNull()
            ->and($authenticator->verify($secret, '12345'))->toBeNull()
            ->and($authenticator->verify($secret, '<script>'))->toBeNull();
    });

    it('draws the QR itself, with no call to anybody', function () {
        $authenticator = app(TwoFactorAuthenticator::class);
        $admin = User::factory()->admin()->create(['email' => 'boss@steamstorebd.com']);
        $secret = $authenticator->generateSecret();

        $svg = $authenticator->qrCodeSvg($admin, $secret);

        expect($svg)->toStartWith('<svg')
            ->and($authenticator->otpAuthUri($admin, $secret))
            ->toStartWith('otpauth://totp/')
            ->toContain($secret);
    });

    it('issues recovery codes that are not alike', function () {
        $codes = app(TwoFactorAuthenticator::class)->generateRecoveryCodes();

        expect($codes)->toHaveCount(TwoFactorAuthenticator::RECOVERY_CODE_COUNT)
            ->and(array_unique($codes))->toHaveCount(TwoFactorAuthenticator::RECOVERY_CODE_COUNT);
    });
});
