import { http } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { AskFeedbackVote, AskReply, AskTurn } from '@/lib/ask-kita';
import {
    ASK_TIMEOUT_SECONDS,
    BUSY_TEXT,
    FAILED_TEXT,
    parseAnswer,
    threadOf,
} from '@/lib/ask-kita';
import { store as storeAnswer } from '@/routes/public/answers';

const STORAGE_KEY = 'ask-kita-thread';

function storedTurns(): AskTurn[] {
    try {
        const stored = JSON.parse(
            sessionStorage.getItem(STORAGE_KEY) ?? '[]',
        ) as unknown;

        return Array.isArray(stored) ? (stored as AskTurn[]) : [];
    } catch {
        return [];
    }
}

// Ask Kita's conversation, kept in this tab only (sessionStorage) and never sent anywhere but POST /answers. One
// question is in flight at a time; every failure becomes a reply the visitor can read and retry.
export function useAskKita() {
    const [turns, setTurns] = useState<AskTurn[]>(storedTurns);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const controller = useRef<AbortController | null>(null);
    const pendingText = useRef<string | null>(null);
    const cancelledByUser = useRef(false);
    // Talk With Kita calls ask() from a loop that outlives renders, so it reads these instead of state from an old render.
    const latestTurns = useRef(turns);
    const inFlight = useRef(false);

    useEffect(() => {
        latestTurns.current = turns;
        sessionStorage.setItem(STORAGE_KEY, JSON.stringify(turns));
    }, [turns]);

    useEffect(() => () => controller.current?.abort(), []);

    // Resolves with the new turn, or null when nothing was asked, cancelled, or rejected.
    const ask = async (
        question: string,
        {
            replaceId,
            spoken = false,
        }: { replaceId?: string; spoken?: boolean } = {},
    ): Promise<AskTurn | null> => {
        const text = question.trim();

        if (text === '' || inFlight.current) {
            return null;
        }

        inFlight.current = true;
        cancelledByUser.current = false;
        pendingText.current = text;
        setError(null);
        setPending(text);
        const thread = threadOf(latestTurns.current, replaceId);
        const request = new AbortController();
        controller.current = request;
        const timeout = window.setTimeout(
            () => request.abort(),
            ASK_TIMEOUT_SECONDS * 1000,
        );
        let reply: AskReply = {
            status: 'failed',
            text: FAILED_TEXT,
            sources: [],
            links: [],
            voice: null,
        };

        try {
            const response = await http.getClient().request({
                method: 'post',
                url: storeAnswer().url,
                data: { question: text, thread, spoken },
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });
            reply = parseAnswer(response.data) ?? reply;
        } catch (failure) {
            const response = (
                failure as { response?: { status: number; data: string } }
            ).response;
            const status = response?.status ?? null;

            if (status === 429) {
                reply = {
                    status: 'busy',
                    text: BUSY_TEXT,
                    sources: [],
                    links: [],
                    voice: null,
                    tables: [],
                    offers: [],
                    thread: null,
                };
            } else if (status === 422) {
                const body = parseErrors(response?.data ?? '');
                setError(body ?? 'Check the question and try again.');
                setPending(null);
                pendingText.current = null;
                window.clearTimeout(timeout);
                inFlight.current = false;

                return null;
            }
        }

        window.clearTimeout(timeout);
        inFlight.current = false;
        pendingText.current = null;

        // Cleared or stopped by the visitor while waiting: drop the reply cleanly without adding a failed turn.
        if (
            request.signal.aborted &&
            (controller.current !== request || cancelledByUser.current)
        ) {
            return null;
        }

        const turn: AskTurn = {
            id: replaceId ?? crypto.randomUUID(),
            question: text,
            reply,
        };
        setTurns((current) =>
            replaceId
                ? current.map((existing) =>
                      existing.id === replaceId ? turn : existing,
                  )
                : [...current, turn],
        );
        setPending(null);

        return turn;
    };

    // Aborts the active request without wiping existing turns, returning the cancelled question so the input can keep it.
    const cancel = (): string | null => {
        if (!inFlight.current) return null;

        const text = pendingText.current;
        cancelledByUser.current = true;
        inFlight.current = false;
        pendingText.current = null;
        controller.current?.abort();
        controller.current = null;
        setPending(null);

        return text;
    };

    const clear = () => {
        cancelledByUser.current = true;
        inFlight.current = false;
        pendingText.current = null;
        controller.current?.abort();
        controller.current = null;
        setPending(null);
        setError(null);
        setTurns([]);
    };

    const restore = (previous: AskTurn[]) => {
        setTurns(previous);
    };

    const setFeedback = (turnId: string, vote: AskFeedbackVote) => {
        setTurns((current) =>
            current.map((turn) =>
                turn.id === turnId ? { ...turn, feedback: vote } : turn,
            ),
        );
    };

    return {
        turns,
        pending,
        error,
        ask,
        cancel,
        clear,
        restore,
        setFeedback,
        clearError: () => setError(null),
    };
}

function parseErrors(body: string): string | null {
    try {
        const errors = (
            JSON.parse(body) as { errors?: Record<string, string[]> }
        ).errors;

        return errors?.question?.[0] ?? null;
    } catch {
        return null;
    }
}
