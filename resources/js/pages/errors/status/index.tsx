import { Head, Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { home } from '@/routes';
import { dashboard } from '@/routes/capitol';

const messages: Record<number, { title: string; message: string }> = {
    403: {
        title: 'Access Restricted',
        message: 'Your account doesn’t have access to this page.',
    },
    404: {
        title: 'Page Not Found',
        message: 'This link may be out of date.',
    },
    419: {
        title: 'Session Expired',
        message:
            'Your session has expired. Return and sign in again before submitting changes.',
    },
    429: {
        title: 'Too Many Requests',
        message: 'Please wait a moment before trying again.',
    },
    500: {
        title: 'Something Went Wrong',
        message: 'Kita couldn’t complete your request.',
    },
    503: {
        title: 'Temporarily Unavailable',
        message:
            'The service is temporarily unavailable. Please try again later.',
    },
};
const illustratedStatuses = [403, 404, 429, 500];

export default function Status({
    status,
    destination,
    canRetry,
    retryAt,
}: {
    status: number;
    destination: 'dashboard' | 'home';
    canRetry: boolean;
    retryAt: number | null;
}) {
    const message = messages[status] ?? messages[500];
    const [now, setNow] = useState(() => Date.now());
    const wait =
        retryAt === null ? 0 : Math.max(0, Math.ceil(retryAt - now / 1000));
    const illustrated = illustratedStatuses.includes(status);
    const retry = canRetry && [429, 500, 503].includes(status);
    const back = destination === 'dashboard' ? dashboard() : home();

    useEffect(() => {
        if (retryAt === null || Date.now() >= retryAt * 1000) return;

        const timer = window.setInterval(() => {
            const time = Date.now();
            setNow(time);
            if (time >= retryAt * 1000) window.clearInterval(timer);
        }, 250);

        return () => window.clearInterval(timer);
    }, [retryAt]);

    return (
        <>
            <Head title={message.title} />
            <main className="flex min-h-screen items-center justify-center bg-background px-gutter text-foreground">
                <section className="flex w-full max-w-3xl flex-col-reverse items-center gap-5 py-8 text-center md:flex-row md:justify-center md:gap-10 md:text-left">
                    <div className="flex max-w-measure flex-col items-center gap-3 md:items-start">
                        <p className="type-label text-muted-foreground">
                            {status}
                        </p>
                        <h1 className="type-title">{message.title}</h1>
                        <p className="type-body">
                            {wait > 0
                                ? `Try again in ${wait} ${wait === 1 ? 'second' : 'seconds'}.`
                                : message.message}
                        </p>
                        <div className="flex flex-wrap justify-center gap-2 md:justify-start">
                            {retry && (
                                <Button
                                    disabled={wait > 0}
                                    onClick={() => window.location.reload()}
                                >
                                    Try Again
                                </Button>
                            )}
                            <Button
                                asChild
                                variant={retry ? 'outline' : 'default'}
                            >
                                <Link href={back}>
                                    {destination === 'dashboard'
                                        ? 'Back to Dashboard'
                                        : 'Go to Home'}
                                </Link>
                            </Button>
                        </div>
                    </div>
                    {illustrated && (
                        <>
                            <img
                                src={`/brand/errors/kita-${status}-light.png`}
                                alt=""
                                width={512}
                                height={512}
                                className="size-44 object-contain md:size-64 dark:hidden"
                            />
                            <img
                                src={`/brand/errors/kita-${status}-dark.png`}
                                alt=""
                                width={512}
                                height={512}
                                className="hidden size-44 object-contain md:size-64 dark:block"
                            />
                        </>
                    )}
                </section>
            </main>
        </>
    );
}
