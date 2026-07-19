<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Validation\Rules\Password;

class PasswordPolicy
{
    public function __construct(private readonly CompromisedPasswordChecker $compromisedPasswordChecker) {}

    public function rules(bool $required = true, array $extra = []): array
    {
        return array_merge([
            $required ? 'required' : 'nullable',
            'string',
            'max:255',
            Password::min(12)->mixedCase()->numbers()->symbols(),
            $this->compromisedPasswordChecker->notCompromisedRule(),
        ], $extra);
    }
}
