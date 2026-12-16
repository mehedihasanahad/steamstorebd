<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /** A valid base32 secret, for tests only. */
    public const TEST_SECRET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const TEST_RECOVERY_CODES = [
        'AAAAAAAA-BBBBBBBB',
        'CCCCCCCC-DDDDDDDD',
    ];

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /** An account that holds the admin panel -- and so the authenticator gate. */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_admin' => true,
        ]);
    }

    /**
     * An admin who has already paired an authenticator.
     *
     * The secret is fixed so a test can work out the code the phone would be
     * showing. Never use this value anywhere but tests.
     */
    public function withAuthenticator(string $secret = self::TEST_SECRET, array $recoveryCodes = self::TEST_RECOVERY_CODES): static
    {
        return $this->admin()->state(fn (array $attributes) => [
            'two_factor_secret'         => $secret,
            'two_factor_recovery_codes' => $recoveryCodes,
            'two_factor_confirmed_at'   => now(),
            'two_factor_last_used_at'   => null,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
