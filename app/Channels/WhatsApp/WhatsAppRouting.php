<?php

namespace App\Channels\WhatsApp;

/**
 * Reads, from a WhatsApp Business Account notification, which business
 * number each change was for: (WABA ID from the entry, phone number ID from
 * the change's metadata). One delivery can hold several entries and changes.
 */
final class WhatsAppRouting
{
    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{waba_id: ?string, phone_number_id: ?string, field: ?string}>
     */
    public static function targets(array $payload): array
    {
        $targets = [];
        foreach (self::list($payload['entry'] ?? null) as $entry) {
            $waba = self::id($entry['id'] ?? null);
            foreach (self::list($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $metadata = is_array($value['metadata'] ?? null) ? $value['metadata'] : [];
                $targets[] = [
                    'waba_id' => $waba,
                    'phone_number_id' => self::id($metadata['phone_number_id'] ?? null),
                    'field' => is_string($change['field'] ?? null) ? $change['field'] : null,
                ];
            }
        }

        return $targets;
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /** IDs are strings of digits; Meta may send them as strings or numbers. */
    private static function id(mixed $value): ?string
    {
        $id = is_int($value) ? (string) $value : $value;

        return is_string($id) && preg_match('/\A[0-9]{5,64}\z/', $id) ? $id : null;
    }
}
