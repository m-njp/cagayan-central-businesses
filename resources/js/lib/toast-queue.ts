import type { FlashToast } from '../types/ui';

export const TOAST_PREVIEW_MS = 6000;
export const TOAST_LIMIT = 4;

type PauseReason = 'hover' | 'focus' | 'hidden';

export type ToastState = {
    items: FlashToast[];
    announcement: FlashToast | null;
    seen: ReadonlySet<string>;
    expanded: boolean;
    remaining: number;
    deadline: number | null;
    pauses: ReadonlySet<PauseReason>;
};

export const emptyToastState: ToastState = {
    items: [],
    announcement: null,
    seen: new Set(),
    expanded: false,
    remaining: 0,
    deadline: null,
    pauses: new Set(),
};

type ToastAction =
    | { type: 'receive'; toast: FlashToast; now: number }
    | { type: 'pause'; reason: PauseReason; active: boolean; now: number }
    | { type: 'expand'; expanded: boolean; now: number }
    | { type: 'elapsed'; now: number }
    | { type: 'clear' };

export function parseFlashToast(value: unknown): FlashToast | null {
    if (typeof value !== 'object' || value === null) return null;
    if (!('id' in value) || !('message' in value) || !('type' in value))
        return null;

    const { id, message, type } = value;
    if (
        typeof id !== 'string' ||
        !id ||
        typeof message !== 'string' ||
        !message.trim() ||
        (type !== 'success' &&
            type !== 'info' &&
            type !== 'warning' &&
            type !== 'error')
    )
        return null;

    return { id, type, message };
}

function updateClock(
    previous: ToastState,
    next: ToastState,
    now: number,
): ToastState {
    const remaining =
        previous.deadline === null
            ? previous.remaining
            : Math.max(0, previous.deadline - now);
    const running = remaining > 0 && !next.expanded && next.pauses.size === 0;

    return { ...next, remaining, deadline: running ? now + remaining : null };
}

export function toastReducer(
    state: ToastState,
    action: ToastAction,
): ToastState {
    switch (action.type) {
        case 'receive': {
            if (state.seen.has(action.toast.id)) return state;
            const next = {
                ...state,
                items: [...state.items, action.toast].slice(-TOAST_LIMIT),
                announcement: action.toast,
                seen: new Set([...state.seen, action.toast.id]),
                remaining: TOAST_PREVIEW_MS,
                deadline: null,
            };
            return updateClock(next, next, action.now);
        }
        case 'pause': {
            if (state.pauses.has(action.reason) === action.active) return state;
            const pauses = new Set(state.pauses);
            if (action.active) pauses.add(action.reason);
            else pauses.delete(action.reason);
            return updateClock(state, { ...state, pauses }, action.now);
        }
        case 'expand':
            return updateClock(
                state,
                { ...state, expanded: action.expanded },
                action.now,
            );
        case 'elapsed':
            return updateClock(state, state, action.now);
        case 'clear':
            return {
                ...emptyToastState,
                pauses: new Set(state.pauses.has('hidden') ? ['hidden'] : []),
            };
    }
}
