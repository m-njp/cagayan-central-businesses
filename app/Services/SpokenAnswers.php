<?php

namespace App\Services;

use App\Data\AskVoice;
use Illuminate\Support\Facades\Cache;

/**
 * The words Kita reads aloud. Amounts and fiscal years become words a listener expects, and the answer is cut into
 * sentences no longer than Orpheus takes in one request. The parts are kept for as long as an answer is cached, so the
 * audio route only ever voices text the server wrote.
 */
final class SpokenAnswers
{
    private const array SCALES = ['K' => 'thousand', 'M' => 'million', 'B' => 'billion'];

    public function register(string $text): AskVoice
    {
        $parts = $this->parts($text);

        if (blank(config('cagayan.ask.speech_voice')) || $parts === [] || count($parts) > (int) config('cagayan.ask.speech_parts_max')) {
            return new AskVoice(null, $parts);
        }

        $id = substr(hash('sha256', config('cagayan.ask.speech_model').'|'.config('cagayan.ask.speech_voice').'|'.implode("\n", $parts)), 0, 40);
        Cache::put("ask:voice:{$id}", $parts, now()->addMinutes((int) config('cagayan.ask.cache_minutes')));

        return new AskVoice($id, $parts);
    }

    public function part(string $id, int $part): ?string
    {
        $parts = Cache::get("ask:voice:{$id}");

        return is_array($parts) && isset($parts[$part]) ? (string) $parts[$part] : null;
    }

    /** @return list<string> */
    public function parts(string $text): array
    {
        $parts = [];

        foreach (preg_split('/(?<=[.?!])\s+|\n+/u', $this->spoken($text)) ?: [] as $sentence) {
            // The first part is shorter, so Orpheus returns the first sound sooner. wordwrap counts bytes, so a part is
            // never more characters than its limit.
            $limit = (int) config($parts === [] ? 'cagayan.ask.speech_first_part_max' : 'cagayan.ask.speech_part_max');
            $lines = explode("\n", wordwrap(trim($sentence), $limit, "\n", true));

            if ($parts === [] && count($lines) > 1) {
                $rest = trim(implode(' ', array_slice($lines, 1)));
                $lines = [$lines[0], ...explode("\n", wordwrap($rest, (int) config('cagayan.ask.speech_part_max'), "\n", true))];
            }

            foreach ($lines as $part) {
                if (trim($part) !== '') {
                    $parts[] = trim($part);
                }
            }
        }

        return $parts;
    }

    /**
     * "₱1.47 billion" and "₱1.47B" read "1.47 billion pesos", "FY2024" reads "fiscal year 2024", and bold marks, list
     * dashes and step numbers are dropped, so the voice reads plain sentences (a table is never in the text).
     */
    private function spoken(string $text): string
    {
        $text = (string) preg_replace('/\s*\(-?₱[\d,.]+\)/u', '', $text);
        $text = str_replace('**', '', $text);
        $text = (string) preg_replace('/^\s*(?:-|\d+\.)\s+/mu', '', $text);
        $text = (string) preg_replace_callback('/(-?)₱\s?([\d,]+(?:\.\d+)?)\s(thousand|million|billion|milyon|bilyon)\b/u', fn (array $match): string => ($match[1] === '' ? '' : 'minus ')."{$match[2]} {$match[3]} pesos", $text);
        $text = (string) preg_replace_callback('/(-?)₱\s?([\d,]+(?:\.\d+)?)\s?([KMB])\b/u', fn (array $match): string => ($match[1] === '' ? '' : 'minus ')."{$match[2]} ".self::SCALES[$match[3]].' pesos', $text);
        $text = (string) preg_replace_callback('/(-?)₱\s?([\d,]+(?:\.\d+)?)/u', fn (array $match): string => ($match[1] === '' ? '' : 'minus ')."{$match[2]} pesos", $text);

        return (string) preg_replace('/\bFY\s?((?:19|20)\d\d)\b/u', 'fiscal year $1', $text);
    }
}
