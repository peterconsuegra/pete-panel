<?php

namespace App\Rules;

use App\Models\Site;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A URL a new site may use: a plain domain whose folder is free.
 *
 * The folder is the URL without its dots (Site::projectName), so shopexample.com would land on
 * shop.example.com's folder and "pe.te" on Pete's own. The URL itself is also checked with
 * Rule::unique('sites', 'url').
 */
class SiteUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/\A(?!-)(?:[a-z0-9-]+\.)+[a-z]{2,}\z/i', $value) !== 1) {
            $fail('Please enter a valid domain, e.g. mysite.com or sub.mysite.org');

            return;
        }

        if (! Site::isNameFree(Site::projectName($value))) {
            $fail('This URL cannot be used: another site already has its folder name. Please choose a different one.');
        }
    }
}
