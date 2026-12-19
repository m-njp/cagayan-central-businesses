import { useSyncExternalStore } from 'react';

export type ResolvedAppearance = 'light' | 'dark';

const listeners = new Set<() => void>();
let current: ResolvedAppearance | 'system' = 'system';

const systemDark = () => window.matchMedia('(prefers-color-scheme: dark)');

const resolve = (): ResolvedAppearance =>
    current === 'dark' || (current === 'system' && systemDark().matches)
        ? 'dark'
        : 'light';

function apply(): void {
    const dark = resolve() === 'dark';
    document.documentElement.classList.toggle('dark', dark);
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
    listeners.forEach((listener) => listener());
}

const subscribe = (callback: () => void) => {
    listeners.add(callback);
    return () => listeners.delete(callback);
};

export function initializeTheme(): void {
    if (typeof window === 'undefined') return;
    current =
        (localStorage.getItem('appearance') as typeof current | null) ??
        'system';
    apply();
    requestAnimationFrame(() => {
        document.documentElement.dataset.themeReady = 'true';
    });
    systemDark().addEventListener('change', () => {
        if (current === 'system') apply();
    });
}

export function useAppearance() {
    const resolvedAppearance = useSyncExternalStore(
        subscribe,
        resolve,
        (): ResolvedAppearance => 'light',
    );

    // The cookie lets the server render the dark class before any script runs.
    const updateAppearance = (mode: ResolvedAppearance): void => {
        current = mode;
        localStorage.setItem('appearance', mode);
        document.cookie = `appearance=${mode};path=/;max-age=${365 * 24 * 60 * 60};SameSite=Lax`;
        apply();
    };

    return { resolvedAppearance, updateAppearance };
}
