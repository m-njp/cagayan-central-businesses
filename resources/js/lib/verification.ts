import type { FinanceCitation } from '@/types/economic-performance';

const CHECKED: Record<NonNullable<FinanceCitation['verification']>, string> = {
    person: 'Checked by a person',
    corroborated: 'Two COA reports agree',
    automatic: 'Checked automatically',
};

/**
 * How the figures behind an amount were checked (D55), for its tooltip. A total that rests on any figure checked
 * automatically says so; an amount whose sources carry no method says nothing.
 */
export function checkedLabel(
    sources: Record<string, FinanceCitation> | undefined,
    refs: string[] | undefined,
): string | null {
    const methods = new Set(
        (refs ?? []).map((ref) => sources?.[ref]?.verification ?? null),
    );
    if (!methods.size || methods.has(null)) return null;
    if (methods.size === 1) return CHECKED[[...methods][0]!];
    if (methods.has('automatic'))
        return 'Includes figures checked automatically';
    return 'Checked by a person or by two COA reports';
}
