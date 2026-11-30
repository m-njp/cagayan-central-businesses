<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
});

it('keeps guest Capitol routes indistinguishable from public missing pages', function () {
    foreach ([route('capitol.dashboard'), '/missing-public-page'] as $url) {
        $this->get($url)->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('errors/status/index')
                ->where('status', 404)->where('destination', 'home')->where('retryAt', null));
    }
});

it('offers a Capitol return only to accounts with workspace access', function () {
    $this->actingAs(User::factory()->withoutRole()->create())
        ->get(route('capitol.dashboard'))->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->where('destination', 'home'));

    $this->actingAs(User::factory()->create(['role' => UserRole::Staff]))
        ->get(route('capitol.logs.index'))->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->where('destination', 'dashboard'));
});

it('retains the real rate limit headers on a rejected write', function () {
    config(['cagayan.wishes.per_hour_per_ip' => 1]);
    $this->post(route('public.wishes.store'))->assertRedirect();
    $this->post(route('public.wishes.store'))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertInertia(fn (Assert $page) => $page->where('status', 429)
            ->where('canRetry', false)->where('retryAt', fn (int $deadline) => $deadline >= now()->timestamp));
});

it('keeps generic throttling without retry metadata and preserves JSON errors', function () {
    Route::middleware('web')->get('/__test/error-limit', fn () => abort(429));

    $this->get('/__test/error-limit')->assertTooManyRequests()
        ->assertInertia(fn (Assert $page) => $page->where('retryAt', null)->where('canRetry', true));

    $this->getJson('/__test/error-limit')->assertTooManyRequests()
        ->assertJsonStructure(['message'])->assertJsonMissingPath('component');
});

it('only offers a retry for a failed page read and withholds exception details', function () {
    Route::middleware('web')->match(['GET', 'POST'], '/__test/error-failure', fn () => abort(500, 'private failure detail'));

    foreach (['GET' => true, 'POST' => false] as $method => $canRetry) {
        $this->call($method, '/__test/error-failure')->assertInternalServerError()
            ->assertDontSee('private failure detail')
            ->assertInertia(fn (Assert $page) => $page->where('status', 500)
                ->where('canRetry', $canRetry)->where('destination', 'home'));
    }
});
