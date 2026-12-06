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

export type AskStatus = 'answered' | 'not_found' | 'refused' | 'busy' | 'off';

export type AskSource = { title: string; url: string };

// The words Kita reads aloud, in parts, and the id that fetches each part in Kita's voice; null leaves it to the browser.
export type AskVoice = { id: string | null; parts: string[] };

export type AskAnswer = {
    status: AskStatus;
    text: string;
    sources: AskSource[];
    voice: AskVoice | null;
};

// A reply the visitor sees: the server's answer, or a fallback written here when no answer arrived.
export type AskReply =
    | AskAnswer
    | { status: 'failed'; text: string; sources: []; voice: null };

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

// A checked answer appears one sentence at a time.
export const REVEAL_STEP_MS = 200;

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

// The last turns the server reads a follow-up from. Fallback replies are not answers, so they are left out.
export function historyOf(turns: AskTurn[], limit: number) {
    return turns
        .filter((turn) => turn.reply.status === 'answered')
        .slice(-limit)
        .map((turn) => ({ question: turn.question, answer: turn.reply.text }));
}

// Reads the JSON body of POST /answers, or null when it is not an answer.
export function parseAnswer(body: string): AskAnswer | null {
    try {
        const data = (JSON.parse(body) as { data?: Partial<AskAnswer> }).data;
        const statuses: AskStatus[] = [
            'answered',
            'not_found',
            'refused',
            'busy',
            'off',
        ];

        if (
            !data ||
            typeof data.text !== 'string' ||
            !statuses.includes(data.status as AskStatus)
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
        sentences(reply.text)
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
