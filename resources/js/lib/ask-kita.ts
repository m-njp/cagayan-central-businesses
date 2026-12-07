// Ask Kita's view rules, kept pure so they are tested without a browser (plan 26-12-06-ask-kita).

import type { OrbState } from '@/lib/voice-orb';

// The shared askKita prop (App\Data\AskKitaSettings), null when the box is switched off.
export type AskKitaSettings = {
    questionMax: number;
    noteMax: number;
    recordMaxSeconds: number;
    silenceSeconds: number;
    speechRate: number;
};

export type AskStatus =
    | 'answered'
    | 'clarify'
    | 'not_found'
    | 'refused'
    | 'busy'
    | 'off';

const STATUSES: AskStatus[] = [
    'answered',
    'clarify',
    'not_found',
    'refused',
    'busy',
    'off',
];

export type AskSource = { title: string; url: string };

// The words Kita reads aloud, in parts, and the id that fetches each part in Kita's voice; null leaves it to the browser.
export type AskVoice = { id: string | null; parts: string[] };

// A table under an answer (App\Data\AskTable), built from SQL on the server. Values are decimal strings; a null cell
// is a year with no published figure and reads N/A, never 0.
export type AskTableCell = {
    value: string;
    change: string | null;
    percentChange: string | null;
};

export type AskTable = {
    title: string;
    columns: { label: string; unit: 'peso' | 'count' }[];
    rows: { label: string; cells: (AskTableCell | null)[] }[];
    exact: boolean;
    note: string | null;
};

export type AskAnswer = {
    status: AskStatus;
    text: string;
    sources: AskSource[];
    voice: AskVoice | null;
    tables: AskTable[];
    suggestions: string[];
    // The signed conversation the next question sends back; the browser cannot read it.
    thread: string | null;
};

// A reply the visitor sees: the server's answer, or a fallback written here when no answer arrived. Replies kept in
// the tab from before tables and suggestions existed lack those fields.
export type AskReply =
    | AskAnswer
    | {
          status: 'failed';
          text: string;
          sources: [];
          voice: null;
          tables?: [];
          suggestions?: [];
          thread?: null;
      };

export type AskTurn = { id: string; question: string; reply: AskReply };

// Longer waits get warmer lines.
export const WAIT_STEPS: { after: number; line: string }[] = [
    { after: 0, line: 'Looking through the reports' },
    { after: 4, line: 'Just a moment' },
    { after: 9, line: 'Whew, that is a hard question. Let me think more' },
    { after: 16, line: 'Almost there' },
];

// The server gives up on the model after 20 seconds; the box waits a little longer before saying so.
export const ASK_TIMEOUT_SECONDS = 30;

export const FAILED_TEXT =
    'Kita could not answer just now. Check your connection and try again.';

export const BUSY_TEXT = 'Kita is busy. Try again in a minute.';

export const SUGGESTED_QUESTIONS = [
    'How Is Tuguegarao Doing?',
    'What Is Net Income?',
    'Which Town Has the Highest Income?',
    'How Do I Use the Map?',
];

// A checked answer appears one block at a time.
export const REVEAL_STEP_MS = 200;

// The only marks an answer may carry (instructions.txt): **bold**, "- " bullets and "1. " steps. Anything else is
// plain text, so no model output is ever read as HTML.
export type AskSpan = { text: string; bold: boolean };

export type AskBlock =
    | { kind: 'paragraph'; spans: AskSpan[] }
    | { kind: 'bullets' | 'steps'; items: AskSpan[][] };

export function spans(line: string): AskSpan[] {
    return line
        .split(/(\*\*[^*\n]+?\*\*)/)
        .filter((piece) => piece !== '')
        .map((piece) =>
            /^\*\*[^*\n]+?\*\*$/.test(piece)
                ? { text: piece.slice(2, -2), bold: true }
                : { text: piece, bold: false },
        );
}

export function blocks(text: string): AskBlock[] {
    const result: AskBlock[] = [];
    let paragraph: string[] = [];
    const flush = () => {
        if (paragraph.length > 0) {
            result.push({
                kind: 'paragraph',
                spans: spans(paragraph.join(' ')),
            });
            paragraph = [];
        }
    };

    for (const raw of text.split('\n')) {
        const line = raw.trim();
        const bullet = line.match(/^[-*•]\s+(.*)$/);
        const step = line.match(/^\d+[.)]\s+(.*)$/);
        const kind = bullet ? 'bullets' : step ? 'steps' : null;

        if (kind === null) {
            if (line === '') flush();
            else paragraph.push(line);
            continue;
        }

        flush();
        const item = spans((bullet ?? step)![1]);
        const last = result.at(-1);

        if (last && last.kind === kind) last.items.push(item);
        else result.push({ kind, items: [item] });
    }

    flush();

    return result;
}

// The answer without its marks, as a screen reader or a fallback voice reads it.
export function plainText(text: string): string {
    return text.replace(/\*\*/g, '').replace(/^\s*(?:[-*•]|\d+[.)])\s+/gm, '');
}

// Splits after a sentence end followed by a space, or after a line break, so "₱1.68" and "Sto. Niño" mostly stay
// whole. Joining the pieces gives back the original text.
export function sentences(text: string): string[] {
    return text.split(/(?<=[.?!]\s)|(?<=\n)/).filter((piece) => piece !== '');
}

export function waitStep(seconds: number) {
    return WAIT_STEPS.reduce(
        (step, next) => (seconds >= next.after ? next : step),
        WAIT_STEPS[0],
    );
}

// Busy, off and failed replies offer Try Again; the others are final.
export function canRetry(reply: AskReply): boolean {
    return reply.status === 'busy' || reply.status === 'failed';
}

// The thread a new question carries on: the latest one the server sealed before this question. A retried turn carries
// on from the turns before it, never from its own failed reply.
export function threadOf(turns: AskTurn[], replaceId?: string): string | null {
    const index = replaceId
        ? turns.findIndex((turn) => turn.id === replaceId)
        : -1;
    const before = index >= 0 ? turns.slice(0, index) : turns;

    return before.findLast((turn) => turn.reply.thread)?.reply.thread ?? null;
}

// Reads the JSON body of POST /answers, or null when it is not an answer.
export function parseAnswer(body: string): AskAnswer | null {
    try {
        const data = (JSON.parse(body) as { data?: Partial<AskAnswer> }).data;

        if (
            !data ||
            typeof data.text !== 'string' ||
            !STATUSES.includes(data.status as AskStatus)
        ) {
            return null;
        }

        const voice = data.voice;

        return {
            status: data.status as AskStatus,
            text: data.text,
            sources: Array.isArray(data.sources) ? data.sources : [],
            voice:
                voice &&
                Array.isArray(voice.parts) &&
                (typeof voice.id === 'string' || voice.id === null)
                    ? { id: voice.id, parts: voice.parts }
                    : null,
            tables: Array.isArray(data.tables) ? data.tables : [],
            suggestions: Array.isArray(data.suggestions)
                ? data.suggestions.filter(
                      (suggestion) => typeof suggestion === 'string',
                  )
                : [],
            thread: typeof data.thread === 'string' ? data.thread : null,
        };
    } catch {
        return null;
    }
}

// What is read aloud: the server's spoken parts, or the sentences of a reply written here. Replies kept from before
// voices existed have no voice field.
export function spokenParts(reply: AskReply): string[] {
    return (
        reply.voice?.parts ??
        sentences(plainText(reply.text))
            .map((piece) => piece.trim())
            .filter((piece) => piece !== '')
    );
}

// Talk With Kita: one turn is listen, write down, think, speak, then listen again.
export type TalkState =
    | 'listening'
    | 'transcribing'
    | 'thinking'
    | 'speaking'
    | 'paused';

export const TALK_LABELS: Record<TalkState, string> = {
    listening: 'Listening',
    transcribing: 'Listening',
    thinking: 'Thinking',
    speaking: 'Speaking',
    paused: 'Tap to Talk',
};

// Kita listens again after any reply she could give; busy, off and failed replies pause the conversation.
export function keepsTalking(reply: AskReply): boolean {
    return (
        reply.status === 'answered' ||
        reply.status === 'clarify' ||
        reply.status === 'not_found' ||
        reply.status === 'refused'
    );
}

export function orbStateFor(state: TalkState): OrbState {
    switch (state) {
        case 'listening':
            return 'listening';
        case 'transcribing':
        case 'thinking':
            return 'thinking';
        case 'speaking':
            return 'speaking';
        case 'paused':
            return 'idle';
    }
}
