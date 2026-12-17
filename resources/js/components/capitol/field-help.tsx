import type { LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { icons } from '@/lib/icons';
import { cn } from '@/lib/utils';

export function FieldHelp({
    label,
    icon: Help = icons.help,
    triggerLabel = `Help for ${label}`,
    className,
    children,
}: {
    label: string;
    icon?: LucideIcon;
    triggerLabel?: string;
    className?: string;
    children: ReactNode;
}) {
    const [open, setOpen] = useState(false);
    return (
        <TooltipProvider>
            <Tooltip open={open} onOpenChange={setOpen}>
                <TooltipTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className={cn('size-8 shrink-0', className)}
                        aria-label={triggerLabel}
                        onClick={(event) => {
                            event.preventDefault();
                            setOpen(true);
                        }}
                    >
                        <Help className="size-4" aria-hidden="true" />
                    </Button>
                </TooltipTrigger>
                <TooltipContent className="max-w-72 type-body">
                    {children}
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    );
}
