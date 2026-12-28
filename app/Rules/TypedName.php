<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/** The name of the thing being deleted, typed out by the person deleting it. */
class TypedName implements ValidationRule
{
    // Runs on a missing or empty value too, so leaving the field out is refused.
    public bool $implicit = true;

    public function __construct(private readonly string $name) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Pages show runs of spaces as one, so nobody could tell that a name holds two.
        if (! is_string($value) || Str::squish($value) !== Str::squish($this->name)) {
            $fail("Nothing was deleted. Type {$this->name} exactly as shown to confirm.");
        }
    }
}
