<?php

namespace App\Api\V1;

use App\Channels\ChannelRegistry;
use App\Channels\ChannelRegistryException;
use App\Tenancy\Business;
use App\Tenancy\BusinessHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/businesses/{slug}  businesses:read
 * PUT /api/v1/businesses/{slug}  businesses:write  (creates when new; slug = dashboard workspace ID)
 */
class BusinessController extends ApiController
{
    public function show(Request $request, string $slug): JsonResponse
    {
        return response()->json(['data' => $this->businessResource($this->business($request, $slug))]);
    }

    public function upsert(Request $request, string $slug, ChannelRegistry $registry): JsonResponse
    {
        abort_unless((bool) preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) && strlen($slug) <= 64, 422, 'Invalid business slug.');
        $existing = Business::query()->firstWhere('slug', $slug);
        if ($existing !== null) {
            $this->business($request, $slug);   // a business-restricted client may only update its own
        } elseif ($this->client($request)->business_id !== null) {
            abort(404, 'Business not found.');   // and may not create others
        }
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', 'regex:/\S/u'], 'is_active' => ['sometimes', 'boolean'],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'business_hours' => ['sometimes', 'nullable', 'array'],
            'after_hours_message' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        if (array_key_exists('business_hours', $input) && $input['business_hours'] !== null) {
            $input['business_hours'] = BusinessHours::normalize($input['business_hours']);
        }
        if (array_key_exists('after_hours_message', $input)) {
            $input['after_hours_message'] = filled($input['after_hours_message']) ? trim($input['after_hours_message']) : null;
        }

        try {
            $business = $registry->upsertBusiness($this->client($request), $slug, $input);
        } catch (ChannelRegistryException $exception) {
            return response()->json(['error' => $exception->reason, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $this->businessResource($business)], $existing === null ? 201 : 200);
    }
}
