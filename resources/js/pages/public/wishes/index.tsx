import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DefinitionList } from '@/components/definition-list';
import { LazyProvinceMap } from '@/components/map/lazy-province-map';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { formatCount, formatDateTime, NOT_AVAILABLE } from '@/lib/format';
import { pageSearchParams } from '@/lib/navigation';
import { home } from '@/routes';
import { index } from '@/routes/public/wishes';
import type { WishPage, WishTally } from '@/types/data';
import { WishForm } from './wish-form';

type Props = {
    page: WishPage;
};

export default function SuggestionsIndex({ page }: Props) {
    const params = pageSearchParams(usePage().url);
    const [editing, setEditing] = useState(false);
    const [town, setTown] = useState(
        params.get('town') ?? page.defaultTown ?? '',
    );
    const [type, setType] = useState(params.get('type') ?? '');
    const [specific, setSpecific] = useState({
        value: page.myWish?.specificBusiness ?? '',
        visible: false,
    });
    const [tally, setTally] = useState(page.tally);
    const [count, setCount] = useState<'shown' | 'counting' | 'failed'>(
        'shown',
    );
    const tallies = useRef(new Map<string, WishTally | null>());
    const cancelCount = useRef<() => void>(undefined);
    useEffect(() => () => cancelCount.current?.(), []);
    useEffect(() => {
        tallies.current.clear();
        setTally(page.tally);
    }, [page]);
    // Keep the original timer while the visitor changes their selection.
    const [formToken] = useState(page.formToken);

    // The selection lives in the URL; only a count not seen yet asks the server, and a newer choice cancels it.
    const choose = (next: { town: string; type: string }, retry = false) => {
        if (!retry && next.town === town && next.type === type) return;
        setTown(next.town);
        setType(next.type);
        cancelCount.current?.();
        const query = {
            ...(next.town ? { town: next.town } : {}),
            ...(next.type ? { type: next.type } : {}),
        };
        const key = `${next.town}:${next.type}`;
        if (!next.town || !next.type || (!retry && tallies.current.has(key))) {
            setTally(tallies.current.get(key) ?? null);
            setCount('shown');
            router.replace({
                url: index({ query }).url,
                preserveState: true,
                preserveScroll: true,
            });
            return;
        }
        const fail = () => {
            setCount('failed');
            return false;
        };
        setTally(null);
        setCount('counting');
        router.get(index(), query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['tally'],
            async: true,
            showProgress: false,
            onCancelToken: ({ cancel }) => {
                cancelCount.current = cancel;
            },
            onSuccess: ({ props }) => {
                if (!('tally' in props)) return void fail();
                const result = props.tally as WishTally | null;
                tallies.current.set(key, result);
                setTally(result);
                setCount('shown');
            },
            onError: fail,
            onHttpException: fail,
            onNetworkError: fail,
        });
    };

    const wish = page.myWish;
    // During the cooldown the visitor sees their suggestion, not a form they cannot send.
    const showForm = editing || page.nextWishAt === null;

    return (
        <>
            <Head title="Suggestions" />

            <div className="flex flex-col gap-4 pt-2">
                <Button
                    variant="ghost"
                    size="icon"
                    className="self-start"
                    asChild
                >
                    <Link href={home()} aria-label="Back to Home">
                        <ArrowLeft aria-hidden="true" />
                    </Link>
                </Button>
                <h1 className="max-w-3xl type-title">
                    What Business Do You Wish for Your Town?
                </h1>
            </div>

            <Card className="overflow-hidden">
                <CardContent className="grid gap-0 p-0 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    <div className="flex flex-col gap-6 p-5 md:p-8">
                        {wish && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>Your Suggestion</CardTitle>
                                    <CardDescription>
                                        {[wish.typeName, wish.specificBusiness]
                                            .filter(Boolean)
                                            .join(' and ')}{' '}
                                        in {wish.townName}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <DefinitionList
                                        items={[
                                            {
                                                term: 'Next new suggestion',
                                                description: page.nextWishAt
                                                    ? formatDateTime(
                                                          page.nextWishAt,
                                                      )
                                                    : 'You can send one now',
                                            },
                                            {
                                                term: 'Edits left',
                                                description: wish.nextEditAt
                                                    ? `None until ${formatDateTime(wish.nextEditAt)}`
                                                    : `${wish.editsLeft} of ${page.editsPerWindow} in ${page.editWindowDays} days`,
                                            },
                                        ]}
                                    />
                                </CardContent>
                                {!editing && wish.editsLeft > 0 && (
                                    <CardFooter>
                                        <Button
                                            variant="outline"
                                            onClick={() => {
                                                setEditing(true);
                                                setSpecific({
                                                    value:
                                                        wish.specificBusiness ??
                                                        '',
                                                    visible:
                                                        !!wish.specificBusiness,
                                                });
                                                choose({
                                                    town: wish.townCode,
                                                    type: wish.typeCode ?? '',
                                                });
                                            }}
                                        >
                                            Edit Suggestion
                                        </Button>
                                    </CardFooter>
                                )}
                            </Card>
                        )}

                        {showForm && (
                            <WishForm
                                page={page}
                                editing={editing}
                                formToken={formToken}
                                town={town}
                                type={type}
                                onChoose={choose}
                                specific={specific}
                                onSpecificChange={setSpecific}
                                onBeforeSubmit={() => {
                                    cancelCount.current?.();
                                    setCount('shown');
                                }}
                                onEndEdit={() => setEditing(false)}
                            />
                        )}
                    </div>

                    <aside className="flex flex-col gap-6 border-t bg-muted p-5 md:p-8 lg:border-t-0 lg:border-l">
                        <div className="h-72 rounded-sm border bg-background p-4 text-primary md:h-96">
                            <LazyProvinceMap
                                water
                                label="Map of the towns of Cagayan with the chosen town filled"
                                highlight={town ? [town] : []}
                                onSelect={
                                    showForm
                                        ? (code) => choose({ town: code, type })
                                        : undefined
                                }
                                className="size-full"
                            />
                        </div>

                        {(tally || count !== 'shown') && (
                            <section
                                aria-labelledby="count-heading"
                                className="flex flex-col gap-4"
                            >
                                <h2 id="count-heading" className="type-heading">
                                    Suggestions So Far
                                </h2>
                                {count === 'counting' ? (
                                    <p
                                        role="status"
                                        className="flex items-center gap-2 type-meta"
                                    >
                                        <Spinner /> Updating Count
                                    </p>
                                ) : tally ? (
                                    <>
                                        <Card className="grid grid-cols-2 gap-px overflow-hidden bg-border py-0">
                                            {[
                                                [
                                                    'Suggestions',
                                                    formatCount(
                                                        tally.wishCount,
                                                    ),
                                                ],
                                                ...(tally.typeName
                                                    ? [
                                                          [
                                                              'Registered Now',
                                                              tally.registeredCount ===
                                                              null
                                                                  ? NOT_AVAILABLE
                                                                  : formatCount(
                                                                        tally.registeredCount,
                                                                    ),
                                                          ],
                                                      ]
                                                    : []),
                                            ].map(([label, value]) => (
                                                <dl
                                                    key={label}
                                                    className="flex min-w-0 flex-col-reverse justify-end gap-2 bg-card p-5 lg:p-6"
                                                >
                                                    <dt className="type-label text-muted-foreground">
                                                        {label}
                                                    </dt>
                                                    {/* Words are not a figure: the figure size clips them in a half-width cell. */}
                                                    <dd
                                                        className={
                                                            value ===
                                                            NOT_AVAILABLE
                                                                ? 'type-heading text-muted-foreground'
                                                                : 'type-figure'
                                                        }
                                                    >
                                                        {value}
                                                    </dd>
                                                </dl>
                                            ))}
                                        </Card>
                                        <p className="type-meta">
                                            {[
                                                tally.typeName,
                                                tally.specificBusiness,
                                            ]
                                                .filter(Boolean)
                                                .join(' and ')}{' '}
                                            in {tally.townName}
                                        </p>
                                    </>
                                ) : (
                                    <div
                                        role="alert"
                                        className="flex flex-col items-start gap-2"
                                    >
                                        <p className="type-body">
                                            The count is not available.
                                        </p>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() =>
                                                choose({ town, type }, true)
                                            }
                                        >
                                            Try Again
                                        </Button>
                                    </div>
                                )}
                            </section>
                        )}
                    </aside>
                </CardContent>
            </Card>
        </>
    );
}
