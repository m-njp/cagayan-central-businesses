<?php

namespace App\Data;

/** One Ask Kita knowledge entry as it is stored in Upstash: the embedded text plus the metadata an answer cites. */
final readonly class AskKnowledgeEntry
{
    /**
     * @param  list<string>  $asks
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $text,
        public array $asks,
        public ?string $page,
        public ?string $sourceUrl,
    ) {}

    /** The text Upstash embeds: other ways of asking help a short question find the right entry. */
    public function embeddedText(): string
    {
        return trim($this->title."\n".$this->text."\n".implode("\n", $this->asks));
    }

    /** @return array{title: string, text: string, page: ?string, source_url: ?string, hash: string} */
    public function metadata(): array
    {
        return [
            'title' => $this->title,
            'text' => $this->text,
            'page' => $this->page,
            'source_url' => $this->sourceUrl,
            'hash' => $this->hash(),
        ];
    }

    public function hash(): string
    {
        return hash('sha256', json_encode([$this->embeddedText(), $this->page, $this->sourceUrl], JSON_THROW_ON_ERROR));
    }
}
