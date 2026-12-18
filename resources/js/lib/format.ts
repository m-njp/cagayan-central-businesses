// Formatting only, no metric math (frontend.md, "Rules for numbers").

import type { TownFigure } from '@/types/data';

export const LOCALE = 'en-PH';

// Same zone as config('cagayan.display_timezone'), so server and browser renders match.
const TIME_ZONE = 'Asia/Manila';

export const NOT_AVAILABLE = 'Not available';
export const HIDDEN_FIGURE = 'Hidden to protect individual businesses';

const SOURCE_NAMES: Record<string, string> = {
    'psa.gov.ph': 'Philippine Statistics Authority',
    'www.coa.gov.ph': 'Commission on Audit',
};

const countFormat = new Intl.NumberFormat(LOCALE);

const dateTimeFormat = new Intl.DateTimeFormat(LOCALE, {
    month: 'long',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    timeZone: TIME_ZONE,
});

export function formatCount(value: number): string {
    return countFormat.format(value);
}

const entryAmountFormat = new Intl.NumberFormat(LOCALE, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

/** An entry without the peso sign, separators or spaces that pasted amounts carry; the server takes plain digits. */
export function plainEntry(value: string): string {
    return value.replace(/[,\s₱]/g, '');
}

/** An entry as it reads outside its field: grouped, amounts with two decimals. Anything else stays as typed, so its error shows. */
export function formatEntry(
    value: string,
    kind: 'numeric' | 'decimal',
): string {
    const plain = plainEntry(value);
    if (kind === 'decimal' && /^-?\d+(\.\d{1,2})?$/.test(plain))
        return entryAmountFormat.format(Number(plain));
    if (kind === 'numeric' && /^\d+$/.test(plain))
        return countFormat.format(Number(plain));
    return value;
}

// "October 6 at 4:12 PM", in residents' local time.
export function formatDateTime(iso: string): string {
    const parts = dateTimeFormat.formatToParts(new Date(iso));
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((p) => p.type === type)?.value ?? '';

    return `${part('month')} ${part('day')} at ${part('hour')}:${part('minute')} ${part('dayPeriod').toUpperCase()}`;
}

// "12-31-2026" from a server date string (YYYY-MM-DD), read as a calendar date: the one date format on screen.
export function formatDate(date: string): string {
    const [year, month, day] = date.slice(0, 10).split('-');
    return `${month}-${day}-${year}`;
}

const entryTimestampFormat = new Intl.DateTimeFormat(LOCALE, {
    year: '2-digit',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
    timeZone: TIME_ZONE,
});

// "11-08-26 14:05" from a server instant: month-day-year, then the 24-hour time, in Philippine time.
export function formatEntryTimestamp(iso: string): string {
    const parts = entryTimestampFormat.formatToParts(new Date(iso));
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((p) => p.type === type)?.value ?? '';

    return `${part('month')}-${part('day')}-${part('year')} ${part('hour')}:${part('minute')}`;
}

const decimalFormat = new Intl.NumberFormat(LOCALE, {
    maximumFractionDigits: 1,
});

// Figures arrive as decimal strings from the server (TownFigure).
export function formatNumber(value: string): string {
    return decimalFormat.format(Number(value));
}

export function formatFigure(
    figure: TownFigure | null | undefined,
    format: (value: string) => string = formatNumber,
): string {
    return figure ? format(figure.value) : NOT_AVAILABLE;
}

export function sourceName(sourceUrl: string): string {
    const { hostname } = new URL(sourceUrl);

    return SOURCE_NAMES[hostname] ?? hostname;
}

const clock = new Intl.DateTimeFormat('en-GB', {
    timeZone: TIME_ZONE,
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
});
const date = new Intl.DateTimeFormat(LOCALE, {
    timeZone: TIME_ZONE,
    weekday: 'short',
    month: 'short',
    day: 'numeric',
    year: 'numeric',
});
const hour = new Intl.DateTimeFormat('en-GB', {
    timeZone: TIME_ZONE,
    hour: '2-digit',
    hourCycle: 'h23',
});
export const formatClock = (value: Date) => clock.format(value);
export const formatWorkspaceDate = (value: Date) => date.format(value);
export const greeting = (value: Date) => {
    const current = Number(hour.format(value));
    return current < 12
        ? 'Good morning'
        : current < 18
          ? 'Good afternoon'
          : 'Good evening';
};
