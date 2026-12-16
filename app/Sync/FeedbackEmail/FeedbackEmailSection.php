<?php

namespace App\Sync\FeedbackEmail;

/**
 * One section of the feedback email (#186, E6). `key` names it (`comment`, `liked`, `disliked`, `personalized`,
 * `workout`, `who`, `history`, `raw`); `lines` is its plain text, one entry per line or list item; `html` is set
 * only on the raw-data section: its JSON already HTML-escaped for the `<pre>`.
 */
final readonly class FeedbackEmailSection
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $key,
        public ?string $heading,
        public array $lines,
        public ?string $html = null,
    ) {}
}
