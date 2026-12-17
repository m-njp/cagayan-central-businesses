import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { icons } from '@/lib/icons';
import { printout } from '@/routes/capitol/report-differences';
import type { ReportDifferenceFamily } from '@/types/finance';
import { FAMILY_LABELS } from '@/lib/finding-guide';

const PRINTED: ReportDifferenceFamily[] = ['report', 'between_reports'];
const ALL = 'all';

/** Prints the selected report year's findings in a new tab: every municipality or one, and either category or both. */
export function PrintDialog({
    open,
    onOpenChange,
    year,
    towns,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    year: number;
    towns: { townCode: string; town: string }[];
}) {
    const [town, setTown] = useState(ALL);
    const [families, setFamilies] = useState<ReportDifferenceFamily[]>(PRINTED);
    const chosen = towns.some((item) => item.townCode === town) ? town : ALL;
    const href = printout({
        query: {
            year: String(year),
            ...(chosen === ALL ? {} : { town: chosen }),
            families: PRINTED.filter((name) => families.includes(name)),
        },
    }).url;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Print Findings</DialogTitle>
                </DialogHeader>
                <div className="flex flex-col gap-4">
                    <Field>
                        <FieldLabel htmlFor="print-year">
                            Report Year
                        </FieldLabel>
                        <output
                            id="print-year"
                            className="font-mono tabular-nums"
                        >
                            {year}
                        </output>
                    </Field>
                    <Field>
                        <FieldLabel htmlFor="print-town">
                            Municipality
                        </FieldLabel>
                        <Select value={chosen} onValueChange={setTown}>
                            <SelectTrigger id="print-town">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    All Municipalities
                                </SelectItem>
                                {towns.map((item) => (
                                    <SelectItem
                                        key={item.townCode}
                                        value={item.townCode}
                                    >
                                        {item.town}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            Findings
                        </legend>
                        {PRINTED.map((name) => (
                            <label
                                key={name}
                                className="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    className="size-4 accent-primary"
                                    checked={families.includes(name)}
                                    onChange={(event) =>
                                        setFamilies(
                                            event.target.checked
                                                ? [...families, name]
                                                : families.filter(
                                                      (item) => item !== name,
                                                  ),
                                        )
                                    }
                                />
                                {FAMILY_LABELS[name]}
                            </label>
                        ))}
                        {families.length === 0 && (
                            <FieldError>
                                Select at least one kind of finding.
                            </FieldError>
                        )}
                    </fieldset>
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    {families.length > 0 ? (
                        <Button asChild>
                            <a
                                href={href}
                                target="_blank"
                                rel="noreferrer"
                                onClick={() => onOpenChange(false)}
                            >
                                <icons.print aria-hidden="true" />
                                Print
                            </a>
                        </Button>
                    ) : (
                        <Button type="button" disabled>
                            <icons.print aria-hidden="true" />
                            Print
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
