import { categoryColor } from '@/lib/category-colors';

// The name is always printed, so color is never the only signal. A single line ends long names in an ellipsis with the full name on hover.
export function CategoryChip({
    name,
    color,
    singleLine = false,
}: {
    name: string;
    color: number;
    singleLine?: boolean;
}) {
    const palette = categoryColor(color);
    return (
        <span
            title={singleLine ? name : undefined}
            className={`inline-flex items-center gap-1.5 rounded-sm px-2 py-0.5 type-meta text-foreground ${singleLine ? 'max-w-full whitespace-nowrap' : 'max-w-48 whitespace-normal'} ${palette.chip}`}
        >
            <span
                className={`size-2 shrink-0 rounded-full ${palette.dot}`}
                aria-hidden="true"
            />
            <span
                className={
                    singleLine ? 'min-w-0 truncate' : 'min-w-0 wrap-anywhere'
                }
            >
                {name}
            </span>
        </span>
    );
}
