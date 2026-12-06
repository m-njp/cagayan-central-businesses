import { useEffect, useRef, useState } from 'react';
import { AskKitaDialog } from '@/components/ask-kita/ask-kita-dialog';
import { useSpring } from '@/hooks/use-spring';
import type { AskKitaSettings } from '@/lib/ask-kita';

// The Ask Kita pill on every public page. It pops in once the page is idle and takes focus back when the dialog closes.
export function AskKitaLauncher({ settings }: { settings: AskKitaSettings }) {
    const [ready, setReady] = useState(false);
    const [open, setOpen] = useState(false);
    const button = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => setReady(true), 600);

        return () => window.clearTimeout(timer);
    }, []);

    useSpring(
        ready ? 1 : 0,
        (value) => {
            if (button.current) {
                button.current.style.transform = `translateY(${(1 - value) * 24}px) scale(${Math.max(value, 0)})`;
            }
        },
        { from: 0 },
    );

    return (
        <>
            <button
                ref={button}
                type="button"
                data-ask-launcher
                aria-haspopup="dialog"
                onClick={() => setOpen(true)}
                className="fixed right-gutter bottom-[calc(3.5rem+var(--spacing)*4+env(safe-area-inset-bottom))] z-30 inline-flex h-touch cursor-pointer items-center gap-2 rounded-sm border bg-card pr-4 pl-3 type-item outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 motion-safe:transition-colors motion-safe:duration-(--duration-quick) lg:right-6 lg:bottom-6"
            >
                <img
                    src="/brand/kita-mark.svg"
                    alt=""
                    className="size-6 dark:hidden"
                />
                <img
                    src="/brand/kita-mark-reverse.svg"
                    alt=""
                    className="hidden size-6 dark:block"
                />
                Ask Kita
            </button>
            {open && (
                <AskKitaDialog
                    settings={settings}
                    onClosed={() => {
                        setOpen(false);
                        button.current?.focus();
                    }}
                />
            )}
        </>
    );
}
