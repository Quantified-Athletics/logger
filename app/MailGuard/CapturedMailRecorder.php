<?php

namespace App\MailGuard;

use App\MailGuard\Models\CapturedMail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Keeps an email the mail gate held back (#189, G3): its headers, HTML and text, the mailer it would have used and
 * the folder and environment that blocked it, then prunes all but the newest rows. Attachments are named, not kept.
 */
class CapturedMailRecorder
{
    public function keep(Email $email, ?string $mailer, string $basePath, string $environment): CapturedMail
    {
        $from = $email->getFrom()[0] ?? null;

        $captured = CapturedMail::query()->create([
            'from_address' => $from?->getAddress(),
            'from_name' => $from !== null ? self::nameOf($from) : null,
            'reply_to_addresses' => self::addressList($email->getReplyTo()),
            'to_addresses' => self::addressList($email->getTo()),
            'cc_addresses' => self::addressList($email->getCc()),
            'bcc_addresses' => self::addressList($email->getBcc()),
            'subject' => $email->getSubject(),
            'html_body' => self::bodyText($email->getHtmlBody()),
            'text_body' => self::bodyText($email->getTextBody()),
            'attachment_names' => array_values(array_map(
                fn ($attachment): string => (string) ($attachment->getFilename() ?? $attachment->getName() ?? 'attachment'),
                $email->getAttachments(),
            )),
            'mailer' => $mailer,
            'base_path' => $basePath,
            'environment' => $environment,
        ]);

        CapturedMail::pruneToNewest();

        return $captured;
    }

    /**
     * @param  array<int, Address>  $addresses
     * @return array<int, array{address: string, name: string|null}>
     */
    public static function addressList(array $addresses): array
    {
        return array_values(array_map(
            fn (Address $address): array => ['address' => $address->getAddress(), 'name' => self::nameOf($address)],
            $addresses,
        ));
    }

    /**
     * @param  array<int, Address>  $addresses
     * @return array<int, string>
     */
    public static function plainAddresses(array $addresses): array
    {
        return array_values(array_map(fn (Address $address): string => $address->getAddress(), $addresses));
    }

    private static function nameOf(Address $address): ?string
    {
        return $address->getName() !== '' ? $address->getName() : null;
    }

    /**
     * @param  resource|string|null  $body
     */
    private static function bodyText(mixed $body): ?string
    {
        if (is_resource($body)) {
            rewind($body);

            return (string) stream_get_contents($body);
        }

        return $body;
    }
}
