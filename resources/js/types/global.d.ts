import type { AskKitaSettings } from '@/lib/ask-kita';
import type { DemoLoginOption } from '@/types/auth';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            simulated: boolean;
            askKita?: AskKitaSettings | null;
            demoLogins?: DemoLoginOption[];
            [key: string]: unknown;
        };
    }
}
