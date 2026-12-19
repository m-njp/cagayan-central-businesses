<?php

namespace App\Http\Middleware;

use App\Data\AskKitaSettings;
use App\Data\Workspace;
use App\Queries\DemoLoginQuery;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        Inertia::encryptHistory($request->routeIs('capitol.*'));

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'simulated' => (bool) config('cagayan.simulated'),
            // Public pages show the Ask Kita button only while the box is switched on.
            ...($request->routeIs('capitol.*') ? [] : ['askKita' => AskKitaSettings::fromConfig()]),
            ...($request->routeIs('capitol.*') && $request->user()?->canEnterWorkspace()
                ? ['workspace' => Workspace::from($request->user(), $request)] : []),
            ...($request->routeIs('admin.login') ? ['notice' => $request->session()->get('notice'), 'demoLogins' => app(DemoLoginQuery::class)->options()] : []),
        ];
    }
}
