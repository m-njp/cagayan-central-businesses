import { FieldHelp } from '@/components/capitol/field-help';
import { Surface } from '@/components/ui/surface';
import { kindLabel, plainFinding } from '@/lib/finding-guide';
import { icons } from '@/lib/icons';
import type { FinanceIssue } from '@/types/finance';

/** Checks that apply to one fiscal year: the year's own and those about the whole report. */
export function checksForYear(issues: FinanceIssue[], fiscalYear: number) {
    return issues.filter(
        (issue) => issue.fiscalYear === null || issue.fiscalYear === fiscalYear,
    );
}

function CheckText({ issue }: { issue: FinanceIssue }) {
    const plain = plainFinding(issue.kind);
    return (
        <span className="flex flex-col gap-0.5">
            <span className="type-item">
                {kindLabel(issue.kind)}
                {issue.severity === 'error' && (
                    <span className="opacity-80"> Needs Review</span>
                )}
            </span>
            <span>{plain ?? issue.message}</span>
            {plain && <span className="opacity-80">{issue.message}</span>}
        </span>
    );
}

/** A warning icon beside a figure; tap or hover shows what was found, in plain words first. */
export function SourceCheckFlag({
    issues,
    subject,
}: {
    issues: FinanceIssue[];
    subject: string;
}) {
    if (!issues.length) return null;
    const blocking = issues.some((issue) => issue.severity === 'error');
    return (
        <FieldHelp
            label={subject}
            icon={icons.warning}
            triggerLabel={`Source Check for ${subject}`}
            className={`-my-1 size-6 ${blocking ? 'text-destructive' : 'text-muted-foreground'}`}
        >
            <span className="flex flex-col gap-2">
                {issues.map((issue, index) => (
                    <CheckText key={index} issue={issue} />
                ))}
            </span>
        </FieldHelp>
    );
}

/** Checks no table row shows: about the whole report, or a line the table leaves out (Net Income is computed). */
export function SourceChecks({ issues }: { issues: FinanceIssue[] }) {
    if (!issues.length) return null;
    const Warning = icons.warning;
    return (
        <Surface title="Source Checks">
            <ul className="divide-y">
                {issues.map((issue, index) => (
                    <li
                        key={index}
                        className="flex items-start gap-2 px-panel py-2 type-body"
                    >
                        <Warning
                            aria-hidden="true"
                            className={`mt-0.5 size-4 shrink-0 ${issue.severity === 'error' ? 'text-destructive' : 'text-muted-foreground'}`}
                        />
                        <span className="min-w-0 flex-1">
                            <span className="type-item">
                                {kindLabel(issue.kind)}
                            </span>{' '}
                            {plainFinding(issue.kind) ?? issue.message}
                        </span>
                        {plainFinding(issue.kind) && (
                            <FieldHelp
                                label={kindLabel(issue.kind)}
                                triggerLabel={`Details for ${kindLabel(issue.kind)}`}
                                className="-my-1.5 size-7"
                            >
                                {issue.message}
                            </FieldHelp>
                        )}
                    </li>
                ))}
            </ul>
        </Surface>
    );
}
