import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { ComponentType } from 'react';
import { ToastStack } from '@/components/ui/toast-stack';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import PublicLayout from '@/layouts/public-layout';
import CapitolLayout from '@/layouts/capitol-layout';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
const pages = import.meta.glob<{ default: ComponentType }>(
    './pages/**/index.tsx',
);

void createInertiaApp({
    async resolve(name) {
        const page = await resolvePageComponent(`./pages/${name}.tsx`, pages);
        return page.default;
    },
    title: (title) => (title ? `${title} - ${appName}` : appName),
    // A printout is printed on its own, without the workspace sidebar and header.
    layout: (name) =>
        name.startsWith('public/')
            ? PublicLayout
            : name.startsWith('capitol/') && !name.endsWith('/printout/index')
              ? CapitolLayout
              : null,
    strictMode: true,
    withApp(app, { page }) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <ToastStack initialPage={page} />
            </TooltipProvider>
        );
    },
    progress: {
        color: 'var(--primary)',
    },
});

initializeTheme();
