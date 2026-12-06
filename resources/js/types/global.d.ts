import type { AskKitaSettings } from '@/lib/ask-kita';
import type { Auth, DemoLoginOption } from '@/types/auth';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            simulated: boolean;
            askKita?: AskKitaSettings | null;
            demoLogins?: DemoLoginOption[];
            [key: string]: unknown;
        };
    }
}
