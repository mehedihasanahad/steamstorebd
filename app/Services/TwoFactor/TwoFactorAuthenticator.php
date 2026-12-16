<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * The whole of the second factor: no account, no API, no network.
 *
 * TOTP (RFC 6238) is an offline agreement between this server and the phone.
 * They share one random secret, and each works out the same six digits from
 * that secret plus the current 30-second slice of the clock. Nothing is sent
 * anywhere to check a code -- the comparison happens here, in PHP, which is
 * why this costs nothing and depends on nobody. The QR code is drawn locally
 * too: it is only the `otpauth://` URI rendered as squares, so the secret
 * never passes through an image service on its way to the phone.
 *
 * Two deliberate choices live here:
 *
 * - A window of 1, so a code is accepted one slice either side of now. Phone
 *   clocks drift, and refusing a code because somebody's handset is eleven
 *   seconds fast produces a support ticket, not security.
 *
 * - verifyKeyNewer rather than verifyKey, so a code that has been used cannot
 *   be used again inside its own window. Without it, a code glimpsed over a
 *   shoulder stays good for up to another minute.
 */
class TwoFactorAuthenticator
{
    /** Enough to recover from a lost phone more than once, few enough to print. */
    public const RECOVERY_CODE_COUNT = 8;

    /** One 30-second slice either side of now, for clock drift. */
    private const WINDOW = 1;

    public function __construct(private readonly Google2FA $engine) {}

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    /**
     * Check a six-digit code against the secret.
     *
     * Returns the TOTP counter the code belonged to, which the caller stores
     * so the same code is refused next time, or null if it does not check out.
     *
     * $lastUsedAt is the counter of the previous accepted code; pass the value
     * held on the user so replays are caught.
     */
    public function verify(string $secret, string $code, ?int $lastUsedAt = null): ?int
    {
        $code = $this->normalise($code);

        // Six digits, nothing else: anything shorter would otherwise reach
        // the engine, which throws on malformed input rather than returning
        // false, and a stray exception here is a 500 on the login screen.
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        // Zero rather than null when nothing has been used yet: handed a
        // null the engine answers a bare `true` instead of the slice the code
        // came from, and that slice is the whole point -- it is what makes
        // the next attempt with the same digits fail.
        $result = $this->engine->verifyKeyNewer($secret, $code, $lastUsedAt ?? 0, self::WINDOW);

        return is_int($result) ? $result : null;
    }

    /** Strips the space authenticator apps display between the two triples. */
    public function normalise(string $code): string
    {
        return preg_replace('/\s+/', '', $code) ?? '';
    }

    /**
     * The `otpauth://` URI the authenticator app reads.
     *
     * The issuer is the shop name and the label the admin's address, so
     * somebody with several accounts in one app can tell them apart.
     */
    public function otpAuthUri(User $user, string $secret): string
    {
        return $this->engine->getQRCodeUrl(
            config('app.name'),
            $user->email,
            $secret,
        );
    }

    /**
     * The same URI as an inline SVG.
     *
     * SVG rather than PNG because it needs no imagick or GD extension on the
     * host, and inline rather than a file because the secret must not be left
     * sitting in public storage waiting to be guessed.
     */
    public function qrCodeSvg(User $user, string $secret, int $size = 240): string
    {
        $writer = new Writer(new ImageRenderer(
            new RendererStyle(
                size: $size,
                margin: 2,
                fill: Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(17, 24, 39)),
            ),
            new SvgImageBackEnd(),
        ));

        // The writer emits an XML declaration, which is invalid halfway down
        // an HTML document.
        return preg_replace('/^<\?xml.*?\?>\s*/', '', $writer->writeString(
            $this->otpAuthUri($user, $secret),
        )) ?? '';
    }

    /**
     * A fresh set of one-use recovery codes.
     *
     * Shaped XXXXXXXX-XXXXXXXX so they read back correctly over the phone,
     * and drawn from Str::random, which is cryptographically secure.
     */
    public function generateRecoveryCodes(): array
    {
        return collect(range(1, self::RECOVERY_CODE_COUNT))
            ->map(fn (): string => strtoupper(Str::random(8) . '-' . Str::random(8)))
            ->all();
    }

    /** Spaced for the eye, so a secret typed in by hand is typed correctly. */
    public function formatSecretForDisplay(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }
}
