<?php

namespace App\Data;

/**
 * One Ask Kita knowledge entry as it is stored in Upstash: the embedded text plus the metadata an answer cites. The
 * topic groups entries (finances, glossary, business-categories, using-kita, start-business), and the section names
 * where the entry sits, so a short entry still carries its place in the whole ("Glossary > NTA").
 */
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
        public string $topic = 'using-kita',
        public ?string $section = null,
    ) {}

    /** The text Upstash embeds: where the entry sits, then other ways of asking, help a short question find it. */
    public function embeddedText(): string
    {
        $place = $this->section === null ? '' : "{$this->section} > {$this->title}\n";

        return trim($place.$this->title."\n".$this->text."\n".implode("\n", $this->asks));
    }

    /** @return array{title: string, text: string, page: ?string, source_url: ?string, topic: string, hash: string} */
    public function metadata(): array
    {
        return [
            'title' => $this->title,
            'text' => $this->text,
            'page' => $this->page,
            'source_url' => $this->sourceUrl,
            'topic' => $this->topic,
            'hash' => $this->hash(),
        ];
    }

    public function hash(): string
    {
        return hash('sha256', json_encode([$this->embeddedText(), $this->page, $this->sourceUrl, $this->topic], JSON_THROW_ON_ERROR));
    }
}
