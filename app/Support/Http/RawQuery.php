<?php

namespace App\Support\Http;

use Illuminate\Http\Request;

/**
 * Reads query parameters from the raw query string, keeping dots in names.
 *
 * PHP rewrites "hub.mode" to "hub_mode" when it parses $_GET, and Meta's
 * webhook verification uses dotted names, so we parse QUERY_STRING ourselves.
 */
final class RawQuery
{
    /** @return array<string, list<string>> every value for every name, in order */
    public static function all(Request $request): array
    {
        $raw = (string) $request->server('QUERY_STRING', '');
        $params = [];
        if ($raw === '') {
            return $params;
        }
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[urldecode($name)][] = urldecode($value);
        }

        return $params;
    }

    /** The single value of a parameter; null when missing or sent more than once. */
    public static function one(Request $request, string $name): ?string
    {
        $values = self::all($request)[$name] ?? [];

        return count($values) === 1 ? $values[0] : null;
    }
}
