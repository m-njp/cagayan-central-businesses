<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicApiBusinessesRequest;
use App\Models\Business;
use App\Queries\PublicBusinessesQuery;
use Illuminate\Http\JsonResponse;

/** Public read-only API v1 (D51). Every response says whether the records are simulated (P13). */
final class PublicBusinessApiController extends Controller
{
    public function index(PublicApiBusinessesRequest $request, PublicBusinessesQuery $query): JsonResponse
    {
        $page = $query->listing($request->filters());

        return $this->respond($page->rows, ['perPage' => $page->perPage, 'nextCursor' => $page->nextCursor]);
    }

    public function show(Business $business, PublicBusinessesQuery $query): JsonResponse
    {
        return $this->respond($query->profile($business));
    }

    /** @param  array<string, mixed>  $meta */
    private function respond(mixed $data, array $meta = []): JsonResponse
    {
        $simulated = (bool) config('cagayan.simulated');

        return response()->json(['data' => $data, 'meta' => ['simulated' => $simulated, ...$meta]])
            ->withHeaders($simulated ? ['X-Simulated-Data' => 'true'] : []);
    }
}
