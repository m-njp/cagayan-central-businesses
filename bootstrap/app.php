<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectAdminSession;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance']);

        // No redirect target for guests. The exception below turns it into a 404 (D20).
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->web(append: [
            ProtectAdminSession::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Guests on a login-only page get a plain 404, not a redirect that reveals the login path (D20).
        $exceptions->map(AuthenticationException::class, fn () => new NotFoundHttpException);

        // Every API 404 reads the same, so an answer never reveals that an unapproved record exists (P15).
        $exceptions->render(fn (NotFoundHttpException $exception, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'Not found.'], 404) : null);

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            $status = $response->getStatusCode();
            // The public API always answers in JSON (D51), even to a browser address bar. Ask Kita's audio parts answer
            // with the bare status, which the box reads as "use the browser voice".
            if (in_array($status, [403, 404, 419, 429, 500, 503], true) && ! $request->is('api/*')
                && ! $request->routeIs('public.spoken-answers.show')
                && (! $request->expectsJson() || $request->header('X-Inertia'))) {
                $retryAfter = $status === 429 ? $response->headers->get('Retry-After') : null;
                $retryAt = $retryAfter === null ? null : (ctype_digit($retryAfter)
                    ? now()->getTimestamp() + (int) $retryAfter
                    : strtotime($retryAfter));
                $error = Inertia::render('errors/status/index', [
                    'status' => $status,
                    'destination' => $status !== 404 && $request->routeIs('capitol.*') && $request->user()?->can('capitol')
                        ? 'dashboard' : 'home',
                    'canRetry' => $request->isMethod('GET'),
                    'retryAt' => is_int($retryAt) && $retryAt > 0 ? $retryAt : null,
                ])->toResponse($request)->setStatusCode($status);

                foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset',
                    'Content-Security-Policy', 'Content-Security-Policy-Report-Only', 'Strict-Transport-Security',
                    'Permissions-Policy', 'X-Robots-Tag'] as $header) {
                    if ($response->headers->has($header)) {
                        $error->headers->set($header, $response->headers->all($header));
                    }
                }
                $error->headers->add(['Cache-Control' => 'private, no-store', 'X-Frame-Options' => 'DENY',
                    'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);

                return $error;
            }

            return $response;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
