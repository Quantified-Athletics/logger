<?php

namespace App\MailGuard\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An email the mail gate held back on a machine that may not send (#189, G3). Address columns hold lists of
 * `{address, name}`; only the newest `KEEP_NEWEST` rows are kept.
 *
 * @property string|null $from_address
 * @property string|null $from_name
 * @property array<int, array{address: string, name: string|null}> $reply_to_addresses
 * @property array<int, array{address: string, name: string|null}> $to_addresses
 * @property array<int, array{address: string, name: string|null}> $cc_addresses
 * @property array<int, array{address: string, name: string|null}> $bcc_addresses
 * @property string|null $subject
 * @property string|null $html_body
 * @property string|null $text_body
 * @property array<int, string> $attachment_names
 * @property string|null $mailer
 * @property string $base_path
 * @property string $environment
 */
class CapturedMail extends Model
{
    public const KEEP_NEWEST = 500;

    public const UPDATED_AT = null;

    protected $table = 'captured_mails';

    protected $fillable = [
        'from_address',
        'from_name',
        'reply_to_addresses',
        'to_addresses',
        'cc_addresses',
        'bcc_addresses',
        'subject',
        'html_body',
        'text_body',
        'attachment_names',
        'mailer',
        'base_path',
        'environment',
    ];

    protected function casts(): array
    {
        return [
            'reply_to_addresses' => 'array',
            'to_addresses' => 'array',
            'cc_addresses' => 'array',
            'bcc_addresses' => 'array',
            'attachment_names' => 'array',
        ];
    }

    /**
     * Deletes every row older than the newest `KEEP_NEWEST`.
     */
    public static function pruneToNewest(): void
    {
        $oldestKeptId = static::query()->orderByDesc('id')->skip(self::KEEP_NEWEST - 1)->value('id');

        if ($oldestKeptId !== null) {
            static::query()->where('id', '<', $oldestKeptId)->delete();
        }
    }
}
