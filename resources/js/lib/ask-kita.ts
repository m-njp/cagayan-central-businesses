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
    ranked?: boolean;
};

// A next step Kita offers under its latest answer: the label drawn, the question a tap (or a "yes") asks.
export type AskOffer = { label: string; question: string };

export type AskAnswer = {
    status: AskStatus;
    text: string;
    sources: AskSource[];
    links?: AskSource[];
    voice: AskVoice | null;
    tables: AskTable[];
    offers: AskOffer[];
    // The signed conversation the next question sends back; the browser cannot read it.
    thread: string | null;
};

// A reply the visitor sees: the server's answer, or a fallback written here when no answer arrived.
export type AskReply =
    | AskAnswer
    | {
          status: 'failed';
          text: string;
          sources: [];
          links?: [];
          voice: null;
          tables?: [];
          offers?: [];
          thread?: null;
      };

export type AskFeedbackVote = 'helpful' | 'not_helpful';

export type AskTurn = {
    id: string;
    question: string;
    reply: AskReply;
    feedback?: AskFeedbackVote;
};

export type StarterCard = {
    question: string;
    icon: 'finances' | 'analytics' | 'wishes' | 'businesses';
};

export const STARTER_CARDS: StarterCard[] = [
    {
        question: 'How Is Tuguegarao City Doing?',
        icon: 'finances',
    },
    {
        question: 'Which Town Has the Highest Income?',
        icon: 'analytics',
    },
    {
        question: 'What Business Should I Start in Tuguegarao?',
        icon: 'wishes',
    },
    {
        question: 'How Are Businesses Trending?',
        icon: 'businesses',
    },
];

// Longer waits get warmer lines.
export const WAIT_STEPS: { after: number; line: string }[] = [
    { after: 0, line: 'Looking through the data' },
    { after: 4, line: 'Just a moment' },
    { after: 9, line: 'Checking the numbers carefully' },
    { after: 16, line: 'Almost there' },
];

// The server gives up on the model after 20 seconds per call; the box waits a little longer for tool turns.
export const ASK_TIMEOUT_SECONDS = 35;

export const FAILED_TEXT =
    'Kita could not answer just now. Check your connection and try again.';

export const BUSY_TEXT = 'Kita is busy. Try again in a minute.';

// A checked answer appears one block at a time.
export const REVEAL_STEP_MS = 180;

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

// The answer without its marks, as a screen reader, clipboard copy, or fallback voice reads it.
export function plainText(text: string): string {
    return text.replace(/\*\*/g, '').replace(/^\s*(?:[-*•]|\d+[.)])\s+/gm, '');
}

// Exports an AskTable as clean tab-separated values for pasting into spreadsheets.
export function tableToTsv(table: AskTable): string {
    const header = [
        ...(table.ranked ? ['Rank'] : []),
        'Item',
        ...table.columns.map((column) => column.label),
    ].join('\t');
    let rank = 0;

    const lines = table.rows.map((row) => {
        const isSummary = row.label === 'Sum of Reporting Towns';
        const rankCell = table.ranked
            ? isSummary
                ? ''
                : String(++rank)
            : null;
        const cells = row.cells.map((cell) =>
            cell === null ? 'N/A' : cell.value,
        );

        return [
            ...(rankCell !== null ? [rankCell] : []),
            row.label,
            ...cells,
        ].join('\t');
    });

    return [header, ...lines].join('\n');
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

// Busy and failed replies offer Try Again; the others are final.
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
            links: Array.isArray(data.links) ? data.links : [],
            voice:
                voice &&
                Array.isArray(voice.parts) &&
                (typeof voice.id === 'string' || voice.id === null)
                    ? { id: voice.id, parts: voice.parts }
                    : null,
            tables: Array.isArray(data.tables) ? data.tables : [],
            offers: Array.isArray(data.offers)
                ? data.offers.filter(
                      (offer): offer is AskOffer =>
                          typeof offer?.label === 'string' &&
                          typeof offer?.question === 'string',
                  )
                : [],
            thread: typeof data.thread === 'string' ? data.thread : null,
        };
    } catch {
        return null;
    }
}

// What is read aloud: the server's spoken parts, or the sentences of a reply written here.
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
