<?php

namespace App\Data;

/**
 * One Ask Kita knowledge chunk stored in Upstash Vector: contextualized header (Section > Title), aliases (including
 * English/Filipino synonyms), body text, and sample questions, plus clean metadata for retrieval and linking.
 */
final readonly class AskKnowledgeEntry
{
    /**
     * @param  list<string>  $asks
     * @param  list<string>  $aliases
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
        public array $aliases = [],
    ) {}

    /**
     * Contextualized embedding payload: single clean header (no duplicated title), aliases/synonyms so acronyms and
     * Filipino phrasing embed accurately, body text, and representative questions.
     */
    public function embeddedText(): string
    {
        $header = $this->section === null ? $this->title : "{$this->section} > {$this->title}";
        $parts = [$header];

        $aliases = array_values(array_filter($this->aliases, fn (string $alias): bool => strcasecmp($alias, $this->title) !== 0));

        if ($aliases !== []) {
            $parts[] = 'Also known as: '.implode(', ', $aliases);
        }

        $parts[] = $this->text;

        if ($this->asks !== []) {
            $parts[] = 'Questions: '.implode(' | ', $this->asks);
        }

        return implode("\n", $parts);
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
