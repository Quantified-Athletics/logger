<?php

namespace App\DevMail;

use App\MailGuard\Models\CapturedMail;

/**
 * Shows an email the mail gate kept (#189, G4) the way the outbox shows a queued one: addresses as display text,
 * subject, HTML and text as stored, and for a feedback email the raw-data JSON as its text part carries it.
 */
class CapturedMailPreviewer
{
    /**
     * The feedback email's text part ends with a rule, the "Raw data" heading, a blank line and the JSON.
     */
    private const RAW_DATA_PATTERN = '/^-{40}\R+Raw data\R\R(.*)\z/ms';

    public function preview(CapturedMail $captured): MailPreview
    {
        return new MailPreview(
            from: $captured->from_address !== null
                ? [self::displayAddress($captured->from_address, $captured->from_name)]
                : [],
            replyTo: self::displayAddresses($captured->reply_to_addresses),
            to: self::displayAddresses($captured->to_addresses),
            subject: (string) $captured->subject,
            html: (string) $captured->html_body,
            text: $captured->text_body,
            rawJson: self::rawJson($captured->text_body),
        );
    }

    /**
     * @param  array<int, array{address?: mixed, name?: mixed}>|null  $addresses
     * @return list<string>
     */
    public static function displayAddresses(?array $addresses): array
    {
        return array_values(array_map(
            fn (array $address): string => self::displayAddress((string) ($address['address'] ?? ''), $address['name'] ?? null),
            $addresses ?? [],
        ));
    }

    private static function displayAddress(string $address, mixed $name): string
    {
        $name = trim((string) $name);

        return $name !== '' ? "{$name} <{$address}>" : $address;
    }

    private static function rawJson(?string $text): ?string
    {
        if ($text === null || preg_match(self::RAW_DATA_PATTERN, $text, $matches) !== 1) {
            return null;
        }

        $json = trim($matches[1]);

        return $json !== '' ? $json : null;
    }
}
