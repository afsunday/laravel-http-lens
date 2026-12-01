<?php

namespace Afsunday\HttpLens\Support;

class Domain
{
    /**
     * Check a host against '*', 'example.com' or '*.example.com'.
     */
    public static function matches(string $domain, string $host): bool
    {
        // A full URL is accepted too. Only its host is used.
        $domain = preg_replace('~^[a-z][a-z0-9+.-]*://|[:/?#].*$~', '', strtolower(trim($domain)));
        $host = rtrim(strtolower($host), '.');

        if ($domain === '*') {
            return true;
        }

        if (str_starts_with($domain, '*.')) {
            return str_ends_with($host, substr($domain, 1));
        }

        return $domain !== '' && $domain === $host;
    }

    /**
     * Check a host against a list of domains.
     *
     * @param  array<int, string>  $domains
     */
    public static function matchesAny(array $domains, string $host): bool
    {
        foreach ($domains as $domain) {
            if (self::matches((string) $domain, $host)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the value of the first domain that matches a host.
     *
     * @param  array<string, mixed>  $rules
     */
    public static function first(array $rules, string $host): mixed
    {
        foreach ($rules as $domain => $value) {
            if (self::matches((string) $domain, $host)) {
                return $value;
            }
        }

        return null;
    }
}
