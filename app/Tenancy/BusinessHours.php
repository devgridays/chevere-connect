<?php

namespace App\Tenancy;

use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Weekly business hours: {"mon": [["09:00","18:00"]], ..., "sun": []}.
 * Up to two ranges a day, HH:MM, each ending after it starts, not overlapping.
 */
final class BusinessHours
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const MAX_RANGES = 2;

    /**
     * Validates and normalizes (ranges sorted). Throws ValidationException under $field.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function normalize(mixed $hours, string $field = 'business_hours'): array
    {
        if (! is_array($hours)) {
            throw ValidationException::withMessages([$field => 'Business hours must be an object with one entry per weekday.']);
        }
        $out = [];
        foreach (self::DAYS as $day) {
            $ranges = $hours[$day] ?? [];
            if (! is_array($ranges) || count($ranges) > self::MAX_RANGES) {
                throw ValidationException::withMessages(["$field.$day" => 'Each day has at most two time ranges.']);
            }
            $clean = [];
            foreach (array_values($ranges) as $range) {
                if (! is_array($range) || count($range) !== 2 || ! self::isTime($range[0] ?? null) || ! self::isTime($range[1] ?? null)) {
                    throw ValidationException::withMessages(["$field.$day" => 'Use times like 09:00.']);
                }
                if ($range[1] <= $range[0]) {
                    throw ValidationException::withMessages(["$field.$day" => 'The closing time must be after the opening time.']);
                }
                $clean[] = [$range[0], $range[1]];
            }
            usort($clean, fn (array $a, array $b): int => strcmp($a[0], $b[0]));
            if (count($clean) === 2 && $clean[1][0] < $clean[0][1]) {
                throw ValidationException::withMessages(["$field.$day" => 'The two time ranges of the same day cannot overlap.']);
            }
            $out[$day] = $clean;
        }
        if (array_diff(array_keys($hours), self::DAYS) !== []) {
            throw ValidationException::withMessages([$field => 'Unknown weekday in business hours.']);
        }

        return $out;
    }

    /** @param array<string, list<array{0: string, 1: string}>>|null $hours null means always open */
    public static function isOpen(?array $hours, string $timezone, CarbonInterface $moment): bool
    {
        if ($hours === null) {
            return true;
        }
        $local = $moment->copy()->setTimezone($timezone);
        $day = self::DAYS[$local->dayOfWeekIso - 1];
        $time = $local->format('H:i');
        foreach ($hours[$day] ?? [] as [$from, $to]) {
            if ($time >= $from && $time < $to) {
                return true;
            }
        }

        return false;
    }

    private static function isTime(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $value);
    }
}
