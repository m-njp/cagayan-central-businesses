import { FieldHelp } from '@/components/capitol/field-help';
import { Field, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { selectedBusiness } from '@/lib/analytics';
import { NOT_AVAILABLE } from '@/lib/format';
import type { SelectOption } from '@/types/data';
import type {
    AnalyticsCatalog,
    AnalyticsFilters,
} from '@/types/economic-performance';

const BUSINESS_SECTIONS = [
    { dimension: 'category', label: 'Business Categories' },
    { dimension: 'industry', label: 'Official Industries' },
] as const;

function Picker({
    id,
    label,
    value,
    options,
    sections,
    onChange,
    help,
    compact = false,
    hideLabel = false,
    placeholder = NOT_AVAILABLE,
}: {
    id: string;
    label: string;
    value: string;
    options?: SelectOption[];
    sections?: { label: string; options: SelectOption[] }[];
    help?: string;
    compact?: boolean;
    hideLabel?: boolean;
    placeholder?: string;
    onChange: (value: string) => void;
}) {
    const optionItem = (option: SelectOption) => (
        <SelectItem key={option.value} value={option.value}>
            {option.label}
        </SelectItem>
    );

    return (
        <Field
            orientation={compact ? 'horizontal' : 'vertical'}
            className="min-w-0 gap-1"
        >
            <div
                className={
                    hideLabel
                        ? 'sr-only'
                        : `flex items-center gap-1 ${compact ? 'mr-auto shrink-0' : 'min-h-8'}`
                }
            >
                <FieldLabel
                    htmlFor={id}
                    className={compact ? 'text-xs' : undefined}
                >
                    {label}
                </FieldLabel>
                {help && <FieldHelp label={label}>{help}</FieldHelp>}
            </div>
            <Select
                value={value}
                onValueChange={onChange}
                disabled={!options?.length && !sections?.length}
            >
                <SelectTrigger
                    variant="quiet"
                    size={compact ? 'sm' : 'default'}
                    id={id}
                    className={
                        compact
                            ? `md:text-xs ${hideLabel ? 'max-w-full' : 'max-w-[65%]'}`
                            : 'w-full'
                    }
                    title={
                        compact
                            ? options?.find((option) => option.value === value)
                                  ?.label
                            : undefined
                    }
                >
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent align={compact && !hideLabel ? 'end' : 'start'}>
                    {options?.map(optionItem)}
                    {sections?.map((section) => (
                        <SelectGroup key={section.label}>
                            <SelectLabel>{section.label}</SelectLabel>
                            {section.options.map(optionItem)}
                        </SelectGroup>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    );
}

/**
 * The business trend selections. Compact is the Capitol filter panel, which also picks the Municipality and lists
 * one picker per grouping; the public Economy page picks its town on the map and groups both in one picker.
 */
export function AnalyticsPickers({
    catalog,
    filters,
    onChange,
    idPrefix,
    compact = false,
}: {
    catalog: AnalyticsCatalog;
    filters: AnalyticsFilters;
    onChange: (patch: Partial<AnalyticsFilters>) => void;
    idPrefix: string;
    compact?: boolean;
}) {
    const business =
        catalog.businesses?.townCode === filters.town
            ? catalog.businesses
            : null;
    const sections = BUSINESS_SECTIONS.map((section) => ({
        ...section,
        options: business?.groups[section.dimension] ?? [],
    })).filter((section) => section.options.length > 0);
    const selected = selectedBusiness(catalog, filters);

    if (!compact)
        return (
            business && (
                <Picker
                    id={`${idPrefix}-business`}
                    label="Show Trends For"
                    help="Kita manages business categories. Official industries use the Philippine Standard Industrial Classification."
                    value={selected?.key ?? ''}
                    sections={sections}
                    onChange={(group) => {
                        const section = sections.find((item) =>
                            item.options.some(
                                (option) => option.value === group,
                            ),
                        );
                        if (section)
                            onChange({ dimension: section.dimension, group });
                    }}
                />
            )
        );

    return (
        <>
            <div className="border-b pb-1 last:border-b-0">
                <Picker
                    id={`${idPrefix}-town`}
                    label="Municipality"
                    compact
                    hideLabel
                    value={filters.town}
                    options={catalog.towns}
                    onChange={(town) => onChange({ town })}
                />
            </div>
            {business && (
                <div className="border-b pb-1 last:border-b-0">
                    {sections.map(({ dimension, options }) => (
                        <Picker
                            key={dimension}
                            id={`${idPrefix}-${dimension}`}
                            label={
                                dimension === 'category'
                                    ? 'Business Category'
                                    : 'Industry'
                            }
                            compact
                            placeholder="Choose"
                            value={
                                filters.dimension === dimension
                                    ? (selected?.key ?? '')
                                    : ''
                            }
                            options={options}
                            onChange={(group) => onChange({ dimension, group })}
                        />
                    ))}
                </div>
            )}
        </>
    );
}
