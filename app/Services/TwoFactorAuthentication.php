<?php

namespace App\Services;

use App\Models\User;
use App\Services\Demo\DemoMode;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorAuthentication
{
    private const int RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(config()->string('app.name', 'Lifna'), $user->email, $secret);
    }

    public function qrCodeSvg(User $user, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 0), new SvgImageBackEnd));

        $svg = $writer->writeString($this->otpauthUrl($user, $secret));

        // Drop the XML declaration so the SVG can be inlined in the page.
        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }

    public function verifyCode(string $secret, string $code, ?User $user = null): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        // window 1 = the previous, current and next 30s step, for clock drift.
        if (! $this->google2fa->verifyKey($secret, $code, 1)) {
            return false;
        }

        // A code stays valid for up to 90s, so remember it to stop someone replaying one they watched being typed.
        return ! $user instanceof User || Cache::add("two-factor-used:{$user->id}:{$code}", true, 120);
    }

    public function verify(User $user, string $code): bool
    {
        $secret = $user->getTwoFactorSecretDecrypted();

        return $secret !== null && $this->verifyCode($secret, $code, $user);
    }

    public function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        $codes = $user->getTwoFactorRecoveryCodesDecrypted();

        foreach ($codes as $index => $stored) {
            if (hash_equals($stored, $code)) {
                unset($codes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function enable(User $user, string $secret): array
    {
        $codes = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $codes;
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    public function isRequired(): bool
    {
        if (DemoMode::enabled() && ! config('lifna.demo.two_factor')) {
            return false;
        }

        return (bool) config('lifna.two_factor.required');
    }

    /** @return list<string> */
    private function generateRecoveryCodes(): array
    {
        return array_map(
            fn (): string => Str::lower(Str::random(5) . '-' . Str::random(5)),
            range(1, self::RECOVERY_CODE_COUNT),
        );
    }
}
