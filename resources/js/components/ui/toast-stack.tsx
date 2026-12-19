import { router } from '@inertiajs/react';
import { CheckCircle2, CircleAlert, Info, Layers, TriangleAlert } from 'lucide-react';
import { useEffect, useId, useReducer, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Surface } from '@/components/ui/surface';
import { emptyToastState, parseFlashToast, toastReducer } from '@/lib/toast-queue';
import type { FlashToast } from '@/types/ui';

const kinds = {
    success: { icon: CheckCircle2, label: 'Success', color: 'text-status-renewed' },
    info: { icon: Info, label: 'Information', color: 'text-primary' },
    warning: { icon: TriangleAlert, label: 'Warning', color: 'text-status-not-renewed' },
    error: { icon: CircleAlert, label: 'Error', color: 'text-destructive' },
};

const stackLayers = [
    'inset-x-1.5 -top-2 -z-10 bg-accent',
    'inset-x-3 -top-4 -z-20 bg-muted',
    'inset-x-[1.125rem] -top-6 -z-30 bg-card',
];

type ToastPage = {
    component: string;
    flash?: Record<string, unknown>;
    clearHistory?: boolean;
};

function ToastMessage({ item }: { item: FlashToast }) {
    const kind = kinds[item.type];
    const Icon = kind.icon;

    return (
        <span className="flex min-w-0 flex-1 items-start gap-2 text-left type-body wrap-anywhere">
            <Icon aria-hidden="true" className={`mt-0.5 size-4 shrink-0 ${kind.color}`} />
            <span className="min-w-0">
                <span className="sr-only">{kind.label}. </span>
                {item.message}
            </span>
        </span>
    );
}

export function ToastStack({ initialPage }: { initialPage: ToastPage }) {
    const [state, dispatch] = useReducer(toastReducer, emptyToastState);
    const region = useRef<HTMLElement>(null);
    const listId = useId();
    const newest = state.items.at(-1);
    const fullCard = state.expanded || state.remaining > 0;
    const count = state.items.length;

    useEffect(() => {
        const receive = (value: unknown) => {
            const toast = parseFlashToast(value);
            if (toast) dispatch({ type: 'receive', toast, now: performance.now() });
        };
        const syncVisibility = () => dispatch({
            type: 'pause',
            reason: 'hidden',
            active: document.hidden,
            now: performance.now(),
        });
        const audience = (page: ToastPage) => page.component.split('/')[0];
        let currentAudience = audience(initialPage);
        const stopNavigation = router.on('navigate', ({ detail: { page } }) => {
            const next = audience(page);
            if (page.clearHistory || (next !== 'errors' && next !== currentAudience)) {
                dispatch({ type: 'clear' });
            }
            if (next !== 'errors') currentAudience = next;
        });
        const stopFlash = router.on('flash', ({ detail: { flash } }) => receive(flash.toast));
        document.addEventListener('visibilitychange', syncVisibility);
        syncVisibility();
        receive(initialPage.flash?.toast);

        return () => {
            stopNavigation();
            stopFlash();
            document.removeEventListener('visibilitychange', syncVisibility);
        };
    }, [initialPage]);

    useEffect(() => {
        if (state.deadline === null) return;

        const timer = window.setTimeout(
            () => dispatch({ type: 'elapsed', now: performance.now() }),
            Math.ceil(Math.max(0, state.deadline - performance.now())),
        );
        return () => window.clearTimeout(timer);
    }, [state.deadline]);

    useEffect(() => {
        if (!state.expanded) return;

        const closeOutside = (event: PointerEvent) => {
            if (event.target instanceof Node && !region.current?.contains(event.target)) {
                dispatch({ type: 'expand', expanded: false, now: performance.now() });
            }
        };
        document.addEventListener('pointerdown', closeOutside);
        return () => document.removeEventListener('pointerdown', closeOutside);
    }, [state.expanded]);

    return (
        <>
            <div className="sr-only" role="status" aria-atomic="true">
                {state.announcement && (
                    <span key={state.announcement.id}>
                        {kinds[state.announcement.type].label}. {state.announcement.message}
                    </span>
                )}
            </div>
            {newest && (
                <section
                    ref={region}
                    aria-label="Notifications"
                    data-toast-stack
                    className="pointer-events-none fixed inset-x-gutter bottom-[calc(3.5rem+var(--spacing)*4+env(safe-area-inset-bottom))] z-40 flex max-h-[calc(100dvh-7rem-env(safe-area-inset-bottom))] min-w-0 flex-col items-end lg:right-4 lg:bottom-4 lg:left-auto lg:w-96 lg:max-h-[calc(100dvh-2rem)]"
                    onPointerEnter={(event) => {
                        if (event.pointerType === 'mouse') dispatch({ type: 'pause', reason: 'hover', active: true, now: performance.now() });
                    }}
                    onPointerLeave={() => dispatch({ type: 'pause', reason: 'hover', active: false, now: performance.now() })}
                    onFocusCapture={() => {
                        dispatch({ type: 'pause', reason: 'focus', active: true, now: performance.now() });
                    }}
                    onBlurCapture={(event) => {
                        if (!event.currentTarget.contains(event.relatedTarget)) {
                            dispatch({ type: 'pause', reason: 'focus', active: false, now: performance.now() });
                        }
                    }}
                    onKeyDown={(event) => {
                        if (event.key === 'Escape' && state.expanded) {
                            event.stopPropagation();
                            dispatch({ type: 'expand', expanded: false, now: performance.now() });
                        }
                    }}
                >
                    <div className={`pointer-events-auto relative z-10 isolate max-w-full shrink-0 ${fullCard ? 'w-full' : ''}`}>
                        {stackLayers.slice(0, count - 1).map((layer) => (
                            <span
                                key={layer}
                                aria-hidden="true"
                                data-expanded={state.expanded}
                                className={`pointer-events-none absolute bottom-0 rounded-sm border border-muted-foreground/45 data-[expanded=true]:opacity-0 motion-safe:transition-opacity motion-safe:delay-(--duration-quick) motion-safe:duration-(--duration-quick) motion-safe:ease-out motion-safe:data-[expanded=true]:delay-0 ${layer}`}
                            />
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            className={`h-auto min-h-touch max-w-full justify-start rounded-sm bg-card px-3 py-2 whitespace-normal text-card-foreground shadow-sm ${fullCard ? 'w-full' : ''}`}
                            aria-label={`${count} ${count === 1 ? 'notification' : 'notifications'}${fullCard ? `. ${kinds[newest.type].label}. ${newest.message}` : ''}`}
                            aria-expanded={state.expanded}
                            aria-controls={listId}
                            data-toast-id={newest.id}
                            onClick={() => dispatch({ type: 'expand', expanded: !state.expanded, now: performance.now() })}
                        >
                            <span className="flex min-w-0 flex-1 data-[visible=false]:hidden data-[visible=false]:translate-y-1.5 data-[visible=false]:opacity-0 motion-safe:transition-[opacity,translate,display] motion-safe:transition-discrete motion-safe:duration-(--duration-quick) motion-safe:ease-in" data-visible={fullCard} aria-hidden="true">
                                <ToastMessage item={newest} />
                            </span>
                            {!fullCard && <Layers aria-hidden="true" className="text-primary motion-safe:animate-in motion-safe:fade-in-0 motion-safe:slide-in-from-bottom-[0.375rem] motion-safe:duration-(--duration-base) motion-safe:ease-out" />}
                            {(!fullCard || count > 1) && (
                                <span aria-hidden="true" className="ml-auto shrink-0 rounded-sm bg-muted px-1.5 py-0.5 font-mono text-xs tabular-nums text-muted-foreground">
                                    {count}
                                </span>
                            )}
                        </Button>
                    </div>
                    <div
                        id={listId}
                        data-expanded={state.expanded && count > 1}
                        inert={!state.expanded}
                        className="group/unfold grid min-h-0 w-full grid-rows-[0fr] overflow-hidden data-[expanded=true]:grid-rows-[1fr] motion-safe:transition-[grid-template-rows] motion-safe:duration-(--duration-base) motion-safe:ease-in-out"
                    >
                        <ul className="pointer-events-auto scrollbar-quiet min-h-0 -translate-y-full overflow-y-auto group-data-[expanded=true]/unfold:translate-y-0 motion-safe:transition-[translate] motion-safe:duration-(--duration-base) motion-safe:ease-in-out">
                            {state.items.slice(0, -1).reverse().map((item) => (
                                <li key={item.id} data-toast-id={item.id} className="pt-2">
                                    <Surface className="px-3 py-2 shadow-sm">
                                        <ToastMessage item={item} />
                                    </Surface>
                                </li>
                            ))}
                        </ul>
                    </div>
                </section>
            )}
        </>
    );
}
