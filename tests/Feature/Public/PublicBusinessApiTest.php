<?php

use App\Enums\BusinessStatus;
use App\Enums\RecordStatus;
use App\Models\Barangay;
use App\Models\Business;
use App\Models\BusinessYear;
use App\Models\Municipality;

// Admin-class values that must never reach the public API (P8).
const API_OWNER = 'Sentinel Api Owner';
const API_OWNER_PHONE = '09990002222';
const API_TIN = '123-456-789-000';
const API_ADDRESS = '77 Sentinel Avenue';

beforeEach(function () {
    config(['cagayan.simulated' => true]);
    $this->town = Municipality::factory()->create(['psgc_code' => config('cagayan.performance.demo_town')]);
    $this->barangay = Barangay::factory()->for($this->town)->create();
    $this->business = Business::factory()->inBarangay($this->barangay)->create([
        'business_name' => 'Alpha Cafe', 'owner_name' => API_OWNER, 'contact_number' => API_OWNER_PHONE,
        'tin' => API_TIN, 'street_address' => API_ADDRESS,
    ]);
});

it('lists approved businesses with public fields only and marks simulated records', function () {
    BusinessYear::factory()->for($this->business)->status(BusinessStatus::Renewed, (int) config('cagayan.data.latest_year'))->sales('8812345.67')->create();

    $response = $this->getJson(route('public.api.businesses.index'))
        ->assertOk()
        ->assertHeader('X-Simulated-Data', 'true')
        ->assertJsonPath('meta', ['simulated' => true, 'perPage' => config('cagayan.api.per_page'), 'nextCursor' => null])
        ->assertJsonPath('data.0.id', $this->business->public_id)
        ->assertJsonPath('data.0.town.code', config('cagayan.performance.demo_town'));

    expect(array_keys($response->json('data.0')))->toBe([
        'id', 'name', 'type', 'category', 'barangay', 'town', 'yearEstablished', 'birRegistered', 'permitStatus', 'location',
    ]);
    foreach ([API_OWNER, API_OWNER_PHONE, API_TIN, API_ADDRESS, '8812345'] as $sentinel) {
        $response->assertDontSee($sentinel);
    }
});

it('shows one approved business with public fields only', function () {
    $this->getJson(route('public.api.businesses.show', $this->business))
        ->assertOk()
        ->assertJsonPath('data.name', 'Alpha Cafe')
        ->assertJsonPath('meta', ['simulated' => true])
        ->assertJsonMissingPath('data.owner')
        ->assertDontSee(API_OWNER)->assertDontSee(API_OWNER_PHONE)->assertDontSee(API_TIN)->assertDontSee(API_ADDRESS);
});

it('never sends drafts, submissions or returned records (P15)', function (RecordStatus $status) {
    $hidden = Business::factory()->inBarangay($this->barangay)->status($status)->create();

    $this->getJson(route('public.api.businesses.index'))->assertJsonCount(1, 'data');
    $this->getJson(route('public.api.businesses.show', $hidden))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
})->with([RecordStatus::Draft, RecordStatus::Submitted, RecordStatus::Returned]);

it('never sends the point of a home-based business', function () {
    Business::factory()->inBarangay($this->barangay)->create(['business_name' => 'Beta Home Bakery', 'is_storefront' => false]);

    $this->getJson(route('public.api.businesses.index'))
        ->assertJsonPath('data.0.location', ['lng' => 121.727, 'lat' => 17.6132])
        ->assertJsonPath('data.1.location', null);
});

it('hides simulated records and drops the simulated mark while the flag is off (D37)', function () {
    config(['cagayan.simulated' => false]);

    $this->getJson(route('public.api.businesses.index'))
        ->assertJsonCount(0, 'data')->assertJsonPath('meta.simulated', false)->assertHeaderMissing('X-Simulated-Data');
    $this->getJson(route('public.api.businesses.show', $this->business))->assertNotFound();
});

it('pages through businesses in name order with a cursor', function () {
    config(['cagayan.api.per_page' => 1]);
    $second = Business::factory()->inBarangay($this->barangay)->create(['business_name' => 'Beta Store']);

    $first = $this->getJson(route('public.api.businesses.index'))->assertJsonPath('data.0.name', 'Alpha Cafe');
    $next = $this->getJson(route('public.api.businesses.index', ['cursor' => $first->json('meta.nextCursor')]));

    $next->assertJsonPath('data.0.id', $second->public_id)->assertJsonPath('meta.nextCursor', null);
});

it('filters by town, barangay and category', function () {
    $otherBarangay = Barangay::factory()->for($this->town)->create();
    $other = Business::factory()->inBarangay($otherBarangay)->create();
    $category = $this->business->load('businessType.category')->businessType->category->code;

    $this->getJson(route('public.api.businesses.index', ['town' => $this->town->psgc_code]))->assertJsonCount(2, 'data');
    $this->getJson(route('public.api.businesses.index', ['barangay' => $otherBarangay->psgc_code]))
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->public_id);
    $this->getJson(route('public.api.businesses.index', ['category' => $category]))
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->business->public_id);
});

it('rejects malformed filters with a JSON error', function (array $query) {
    $this->get(route('public.api.businesses.index', $query))->assertUnprocessable()->assertJsonStructure(['message', 'errors']);
})->with([
    'town' => [['town' => 'tuguegarao']],
    'barangay' => [['barangay' => '123']],
    'category' => [['category' => 'Food & Drink']],
]);

it('answers an unknown business with a JSON 404, even to a browser', function (string $id) {
    $this->get(route('public.api.businesses.show', ['business' => $id]))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
})->with(['missing' => '00000000-0000-4000-8000-000000000000', 'malformed' => 'not-a-uuid']);

it('limits each network address to the configured requests per minute', function () {
    $limit = (int) config('cagayan.api.requests_per_minute');
    for ($request = 0; $request < $limit; $request++) {
        $this->getJson(route('public.api.businesses.index'))->assertOk();
    }

    $this->getJson(route('public.api.businesses.index'))->assertTooManyRequests()->assertJsonStructure(['message']);
});

it('is cacheable at the edge, open to other sites and sets no cookie', function () {
    $response = $this->withHeaders(['Origin' => 'https://example.org'])->getJson(route('public.api.businesses.index'));

    $response->assertHeader('Access-Control-Allow-Origin', '*')->assertHeader('ETag')->assertCookieMissing('XSRF-TOKEN');
    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->getCookies())->toBe([]);
    $this->withHeaders(['If-None-Match' => $response->headers->get('ETag')])->getJson(route('public.api.businesses.index'))->assertNotModified();
});
