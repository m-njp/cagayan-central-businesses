import { SourcesChip } from '@/components/ask-kita/ask-kita-turn';
import { VoiceOrb } from '@/components/ask-kita/voice-orb';
import { Button } from '@/components/ui/button';
import { DialogTitle } from '@/components/ui/dialog';
import type { Talk } from '@/hooks/use-talk';
import { TALK_LABELS, orbStateFor } from '@/lib/ask-kita';
import { icons } from '@/lib/icons';

// Talk With Kita: halftone orb, state label, captions, real sources, View Table in Chat when a table was created,
// then Pause or Resume and End. Tapping the orb interrupts Kita, ends your turn early, or starts again.
export function TalkWithKita({
    talk,
    wide,
    onEnd,
}: {
    talk: Talk;
    wide: boolean;
    onEnd: () => void;
}) {
    const paused = talk.state === 'paused';
    const kitaSays =
        talk.caption ??
        (talk.state === 'speaking' || paused ? talk.turn?.reply.text : null);
    const hasTables =
        Boolean(talk.turn?.reply.tables?.length) && talk.state !== 'thinking';

    return (
        <div className="mx-auto grid h-full w-full max-w-2xl grid-rows-[auto_minmax(0,1fr)_auto] gap-4 px-gutter pt-[max(--spacing(4),env(safe-area-inset-top))] pb-[max(--spacing(6),env(safe-area-inset-bottom))]">
            <DialogTitle className="flex min-h-touch items-center pr-12 type-heading">
                Talk With Kita
            </DialogTitle>
            <div className="flex min-h-0 flex-col items-center justify-center gap-6 overflow-y-auto text-center">
                <button
                    type="button"
                    aria-label={
                        talk.state === 'speaking'
                            ? 'Interrupt Kita'
                            : talk.state === 'listening'
                              ? 'Done Speaking'
                              : paused
                                ? 'Start Talking'
                                : TALK_LABELS[talk.state]
                    }
                    className="cursor-pointer rounded-full outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    onClick={talk.tap}
                >
                    <VoiceOrb
                        state={orbStateFor(talk.state)}
                        level={talk.level}
                        size={wide ? 280 : 200}
                    />
                </button>
                <p role="status" className="type-label text-muted-foreground">
                    {TALK_LABELS[talk.state]}
                </p>
                <div className="flex w-full flex-col items-center gap-3">
                    {talk.heard && (
                        <p className="max-w-prose type-body text-muted-foreground">
                            {talk.heard}
                        </p>
                    )}
                    {kitaSays && (
                        <p className="max-w-prose type-subtitle break-words text-foreground">
                            {kitaSays}
                        </p>
                    )}
                    {talk.turn &&
                        talk.state !== 'thinking' &&
                        (talk.turn.reply.sources.length > 0 || hasTables) && (
                            <div className="flex flex-wrap items-center justify-center gap-2">
                                {talk.turn.reply.sources.length > 0 && (
                                    <SourcesChip
                                        sources={talk.turn.reply.sources}
                                        className="self-center"
                                    />
                                )}
                                {hasTables && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="bg-card"
                                        onClick={onEnd}
                                    >
                                        View Table in Chat
                                    </Button>
                                )}
                            </div>
                        )}
                    {talk.notice !== null && (
                        <p role="alert" className="type-meta text-destructive">
                            {talk.notice}
                        </p>
                    )}
                </div>
            </div>
            <div className="flex items-center justify-center gap-4">
                <Button
                    type="button"
                    size="touch"
                    variant={paused ? 'default' : 'outline'}
                    aria-label={paused ? 'Resume' : 'Pause'}
                    className="size-14 rounded-full"
                    onClick={() => (paused ? talk.start() : talk.pause())}
                >
                    {paused ? (
                        <icons.mic aria-hidden="true" />
                    ) : (
                        <icons.pause aria-hidden="true" />
                    )}
                </Button>
                <Button
                    type="button"
                    size="touch"
                    variant="outline"
                    aria-label="End Conversation"
                    className="size-14 rounded-full"
                    onClick={onEnd}
                >
                    <icons.close aria-hidden="true" />
                </Button>
            </div>
        </div>
    );
}
