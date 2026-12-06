import { http } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { AskReply, AskTurn } from '@/lib/ask-kita';
import {
    ASK_TIMEOUT_SECONDS,
    BUSY_TEXT,
    FAILED_TEXT,
    historyOf,
    parseAnswer,
} from '@/lib/ask-kita';
import { store as storeAnswer } from '@/routes/public/answers';

// Matches cagayan.ask.history_turns: the server reads a follow-up from the last two answered turns.
const HISTORY_TURNS = 2;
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
    // Talk With Kita calls ask() from a loop that outlives renders, so it reads these instead of state from an old render.
    const latestTurns = useRef(turns);
    const inFlight = useRef(false);

    useEffect(() => {
        latestTurns.current = turns;
        sessionStorage.setItem(STORAGE_KEY, JSON.stringify(turns));
    }, [turns]);

    useEffect(() => () => controller.current?.abort(), []);

    // Resolves with the new turn, or null when nothing was asked or the question was rejected. A spoken question asks the
    // server for a short answer meant to be heard; replaceId retries a turn in place.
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
        setError(null);
        setPending(text);
        const history = historyOf(
            latestTurns.current.filter((turn) => turn.id !== replaceId),
            HISTORY_TURNS,
        );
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
            voice: null,
        };

        try {
            const response = await http.getClient().request({
                method: 'post',
                url: storeAnswer().url,
                data: { question: text, history, spoken },
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });
            reply = parseAnswer(response.data) ?? reply;
        } catch (failure) {
            // Inertia's client throws an error carrying the response for any status outside 2xx.
            const response = (
                failure as { response?: { status: number; data: string } }
            ).response;
            const status = response?.status ?? null;

            if (status === 429) {
                reply = {
                    status: 'busy',
                    text: BUSY_TEXT,
                    sources: [],
                    voice: null,
                };
            } else if (status === 422) {
                const body = parseErrors(response?.data ?? '');
                setError(body ?? 'Check the question and try again.');
                setPending(null);
                window.clearTimeout(timeout);
                inFlight.current = false;

                return null;
            }
        }

        window.clearTimeout(timeout);
        inFlight.current = false;

        // Cleared while waiting: the answer is dropped.
        if (request.signal.aborted && controller.current !== request) {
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

    const clear = () => {
        inFlight.current = false;
        controller.current?.abort();
        controller.current = null;
        setPending(null);
        setError(null);
        setTurns([]);
    };

    return {
        turns,
        pending,
        error,
        ask,
        clear,
        clearError: () => setError(null),
    };
}

function parseErrors(body: string): string | null {
    try {
        const errors = (
            JSON.parse(body) as { errors?: Record<string, string[]> }
        ).errors;

        return errors?.question?.[0] ?? errors?.history?.[0] ?? null;
    } catch {
        return null;
    }
}
