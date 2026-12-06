import { SimulatedLabel } from '@/components/privacy/simulated-label';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { BirMark, MilestoneMark } from '@/components/business-badges';
import { CategoryIcon } from '@/components/category-icon';
import { LazyBusinessMap } from '@/components/map/lazy-business-map';
import { SearchField } from '@/components/search-field';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Surface } from '@/components/ui/surface';
import { Toggle } from '@/components/ui/toggle';
import { pageSearchParams } from '@/lib/navigation';
import {
    businessQuery,
    businessEmptyState,
    PAGE_SIZE,
    parseBusinessView,
    visibleBusinesses,
} from '@/lib/public-businesses';
import type { BusinessView, TownBusinesses } from '@/lib/public-businesses';
import { index, show } from '@/routes/public/businesses';
import { index as suggestions } from '@/routes/public/wishes';

// One request per town for the whole visit; revisiting a town or changing any other filter asks the server for nothing.
const towns = new Map<string, TownBusinesses>();

type Directory = {
    towns: { value: string; label: string }[];
    categories: { code: string; name: string; color: number }[];
};

export default function PublicBusinesses({
    directory,
    businesses,
}: {
    directory: Directory;
    businesses: TownBusinesses | null;
}) {
    const { url } = usePage();
    const view = parseBusinessView(
        pageSearchParams(url),
        directory.towns,
        businesses?.barangays ?? [],
        directory.categories,
    );
    const town =
        businesses && businesses.town === view.town ? businesses : null;
    const [search, setSearch] = useState(view.q);
    const [highlight, setHighlight] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState<string | null>(null);
    const pendingTown = useRef<string | null>(null);
    const categories = Object.fromEntries(
        directory.categories.map((c) => [c.code, c]),
    );
    const barangayName = Object.fromEntries(
        (town?.barangays ?? []).map((b) => [b.value, b.label]),
    );
    const rows = town ? visibleBusinesses(town.rows, view) : [];
    const empty =
        town && !rows.length ? businessEmptyState(town.rows, view) : null;
    const emptyMessage =
        empty === 'name-miss'
            ? `No listings match “${view.q.trim()}” in ${town?.townName}.`
            : empty === 'filtered'
              ? 'No businesses match these filters.'
              : empty === 'unavailable'
                ? 'No listings are available for this town yet.'
                : '';

    if (businesses) towns.set(businesses.town, businesses);

    const go = (patch: Partial<BusinessView>, replace = false) => {
        const visit = {
            url: index({
                query: businessQuery({ ...view, shown: PAGE_SIZE, ...patch }),
            }).url,
            preserveState: true,
            preserveScroll: true,
        };
        if (replace) router.replace(visit);
        else router.push(visit);
    };

    const chooseTown = (code: string) => {
        const next = {
            ...view,
            town: code,
            barangay: null,
            q: '',
            shown: PAGE_SIZE,
        };
        const target = index({ query: businessQuery(next) }).url;
        const cached = towns.get(code);
        setSearch('');
        setFailed(null);
        pendingTown.current = code;
        if (cached) {
            setLoading(false);
            router.push({
                url: target,
                preserveState: true,
                preserveScroll: true,
                props: (props) => ({ ...props, businesses: cached }),
            });
            return;
        }
        setLoading(true);
        router.get(
            target,
            {},
            {
                only: ['businesses'],
                preserveState: true,
                preserveScroll: true,
                onError: () => {
                    if (pendingTown.current === code) setFailed(code);
                },
                onNetworkError: () => {
                    if (pendingTown.current === code) setFailed(code);
                },
                onHttpException: () => {
                    if (pendingTown.current === code) setFailed(code);
                    return false;
                },
                onFinish: () => {
                    if (pendingTown.current === code) setLoading(false);
                },
            },
        );
    };

    useEffect(() => {
        if (search === view.q) return;
        const timer = setTimeout(() => go({ q: search }, true), 250);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    useEffect(() => setSearch(view.q), [view.q]);

    const choose = (
        label: string,
        value: string | null,
        options: { value: string; label: string }[],
        onChange: (value: string | null) => void,
        all?: string,
    ) => (
        <div className="min-w-0 p-1">
            <Select
                value={value ?? 'all'}
                onValueChange={(next) => onChange(next === 'all' ? null : next)}
                disabled={!town && !!all}
            >
                <SelectTrigger
                    variant="quiet"
                    aria-label={label}
                    className="w-full min-w-0"
                >
                    <SelectValue placeholder={label} />
                </SelectTrigger>
                <SelectContent>
                    {all && <SelectItem value="all">{all}</SelectItem>}
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    return (
        <>
            <Head title="Businesses" />
            <div className="flex flex-col gap-4 pt-4">
                <div className="flex flex-col gap-3">
                    <h1 className="type-title">Businesses</h1>
                    <Surface aria-label="Business Filters">
                        <div className="grid lg:grid-cols-[minmax(0,1.25fr)_minmax(0,2fr)_auto]">
                            <div className="flex min-w-0 flex-wrap items-center gap-1 border-b p-1 lg:border-r lg:border-b-0">
                                <Select
                                    value={view.town ?? undefined}
                                    onValueChange={chooseTown}
                                >
                                    <SelectTrigger
                                        variant="quiet"
                                        aria-label="Town"
                                        className="min-w-0 flex-1"
                                    >
                                        <SelectValue placeholder="Choose a Town" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {directory.towns.map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <SearchField
                                    label="Search by Name"
                                    value={search}
                                    disabled={!town}
                                    onChange={setSearch}
                                    expandedClassName="basis-full sm:basis-40"
                                />
                            </div>
                            <div className="grid min-w-0 grid-cols-2 items-center divide-x border-b lg:border-r lg:border-b-0">
                                {choose(
                                    'Barangay',
                                    view.barangay,
                                    town?.barangays ?? [],
                                    (barangay) => go({ barangay }),
                                    'All Barangays',
                                )}
                                {choose(
                                    'Category',
                                    view.category,
                                    directory.categories.map((c) => ({
                                        value: c.code,
                                        label: c.name,
                                    })),
                                    (category) => go({ category }),
                                    'All Categories',
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-1 p-1">
                                <Toggle
                                    className="h-touch px-3 type-control md:h-control"
                                    disabled={!town}
                                    pressed={view.bir}
                                    onPressedChange={(bir) => go({ bir })}
                                >
                                    BIR Registered
                                </Toggle>
                                {town && (
                                    <Button
                                        variant="outline"
                                        className="h-touch md:h-control lg:hidden"
                                        onClick={() => go({ map: !view.map })}
                                    >
                                        {view.map ? 'Show List' : 'Show Map'}
                                    </Button>
                                )}
                            </div>
                        </div>
                    </Surface>
                </div>

                <p className="sr-only" role="status">
                    {!loading && !failed ? emptyMessage : ''}
                </p>
                {failed ? (
                    <div
                        role="alert"
                        className="flex flex-wrap items-center gap-3 rounded-sm border bg-card p-6 type-body"
                    >
                        Businesses could not load.
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => chooseTown(failed)}
                        >
                            Try Again
                        </Button>
                    </div>
                ) : !town && !loading ? (
                    <p className="rounded-sm border bg-card p-6 type-body text-muted-foreground">
                        Choose a town to see its registered businesses.
                    </p>
                ) : (
                    // From lg the list and the map share one fixed-height panel: the list scrolls inside it, so both edges line up.
                    <div className="grid gap-3 lg:h-[calc(100dvh-12rem)] lg:min-h-[28rem] lg:grid-cols-2">
                        <div
                            className={
                                view.map
                                    ? 'hidden min-h-0 lg:flex lg:flex-col'
                                    : 'flex min-h-0 flex-col'
                            }
                        >
                            {!town || loading ? (
                                <div
                                    className="flex flex-col gap-2"
                                    aria-busy="true"
                                >
                                    {Array.from({ length: 6 }, (_, i) => (
                                        <Skeleton
                                            key={i}
                                            className="h-11 w-full rounded-sm"
                                        />
                                    ))}
                                </div>
                            ) : empty ? (
                                <Surface className="flex-1 justify-center p-panel text-center">
                                    {empty === 'name-miss' && (
                                        <h2 className="type-heading">
                                            No Listings Found
                                        </h2>
                                    )}
                                    <p className="type-body text-muted-foreground">
                                        {emptyMessage}
                                    </p>
                                    {empty === 'name-miss' && (
                                        <Button asChild className="mt-4">
                                            <Link
                                                href={suggestions({
                                                    query: { town: town.town },
                                                })}
                                            >
                                                Make a Wish
                                            </Link>
                                        </Button>
                                    )}
                                </Surface>
                            ) : (
                                <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain rounded-sm border bg-card">
                                    <div className="flex justify-end px-3 pt-3">
                                        <SimulatedLabel />
                                    </div>
                                    <ul className="divide-y">
                                        {rows
                                            .slice(0, view.shown)
                                            .map((row) => {
                                                const category =
                                                    categories[row.category];
                                                return (
                                                    <li
                                                        key={row.id}
                                                        onMouseEnter={() =>
                                                            setHighlight(row.id)
                                                        }
                                                        onMouseLeave={() =>
                                                            setHighlight(null)
                                                        }
                                                    >
                                                        <Link
                                                            href={show(row.id)}
                                                            onFocus={() =>
                                                                setHighlight(
                                                                    row.id,
                                                                )
                                                            }
                                                            className="flex items-center gap-3 px-3 py-2.5 hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                                                        >
                                                            {category && (
                                                                <CategoryIcon
                                                                    code={
                                                                        category.code
                                                                    }
                                                                    name={
                                                                        category.name
                                                                    }
                                                                />
                                                            )}
                                                            <span className="min-w-0 flex-1 truncate type-item">
                                                                {row.name}
                                                            </span>
                                                            {/* Two fixed slots, so every row lines up whichever marks it has. */}
                                                            <span className="grid shrink-0 grid-cols-2 gap-2 *:grid *:size-5 *:place-items-center">
                                                                <span>
                                                                    {row.milestone && (
                                                                        <MilestoneMark
                                                                            years={
                                                                                row.milestone
                                                                            }
                                                                        />
                                                                    )}
                                                                </span>
                                                                <span>
                                                                    {row.bir && (
                                                                        <BirMark />
                                                                    )}
                                                                </span>
                                                            </span>
                                                        </Link>
                                                    </li>
                                                );
                                            })}
                                    </ul>
                                    {rows.length > view.shown && (
                                        <div className="border-t p-2">
                                            <Button
                                                variant="outline"
                                                className="w-full"
                                                onClick={() =>
                                                    go(
                                                        {
                                                            shown:
                                                                view.shown +
                                                                PAGE_SIZE,
                                                        },
                                                        true,
                                                    )
                                                }
                                            >
                                                Show More
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            )}
                            {view.barangay && town && (
                                <p className="pt-2 type-body">
                                    Missing a business in{' '}
                                    {barangayName[view.barangay]}?{' '}
                                    <Link
                                        href={suggestions()}
                                        className="underline underline-offset-2"
                                    >
                                        Suggest One
                                    </Link>
                                </p>
                            )}
                        </div>
                        <div
                            className={`h-[70dvh] lg:h-full ${view.map ? '' : 'hidden lg:block'}`}
                        >
                            {view.town && (
                                <LazyBusinessMap
                                    townCode={view.town}
                                    barangay={view.barangay}
                                    businesses={rows}
                                    highlight={highlight}
                                    onSelect={(id) => router.visit(show(id))}
                                    label="Map of registered businesses"
                                />
                            )}
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}
