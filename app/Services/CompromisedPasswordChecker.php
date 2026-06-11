<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Http;
use Throwable;

class CompromisedPasswordChecker
{
    public function isCompromised(string $password): bool
    {
        if ($password === '' || app()->environment('testing')) {
            return false;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            $response = Http::timeout(3)
                ->accept('text/plain')
                ->withHeaders(['Add-Padding' => 'true'])
                ->get("https://api.pwnedpasswords.com/range/{$prefix}");
        } catch (Throwable) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        foreach (preg_split('/\r\n|\r|\n/', $response->body()) as $line) {
            [$candidateSuffix, $count] = array_pad(explode(':', trim($line), 2), 2, null);

            if ($candidateSuffix && hash_equals($suffix, strtoupper($candidateSuffix)) && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }

    public function notCompromisedRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && $this->isCompromised($value)) {
                $fail('Choose a password that has not appeared in a known data breach.');
            }
        };
    }
}
