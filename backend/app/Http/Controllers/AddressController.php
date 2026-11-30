<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\CustomerAddress;
use App\Services\Routing\RoutingProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddressController extends Controller
{
    public function barangays(): JsonResponse
    {
        $barangays = DB::table('barangays')
            ->join('delivery_zone_barangays', 'delivery_zone_barangays.barangay_id', '=', 'barangays.id')
            ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_barangays.delivery_zone_id')
            ->where('barangays.is_active', true)
            ->where('delivery_zones.is_active', true)
            ->select([
                'barangays.id',
                'barangays.name',
                'delivery_zones.id as delivery_zone_id',
                'delivery_zones.name as delivery_zone_name',
                'delivery_zones.fixed_delivery_fee',
            ])
            ->orderBy('barangays.name')
            ->get()
            ->groupBy('id')
            ->filter(fn ($zones) => $zones->count() === 1)
            ->map(fn ($zones) => $zones->first())
            ->values();

        return response()->json(['barangays' => $barangays]);
    }

    public function index(Request $request): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        return response()->json([
            'addresses' => $profile->addresses()->with('barangay')->get(),
        ]);
    }

    public function geocode(Request $request, RoutingProvider $routing): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:500'],
        ]);

        $results = $routing->geocode($validated['text']);

        return response()->json([
            'results' => $results ?? [],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:64'],
            'recipient_full_name' => ['required', 'string', 'max:150'],
            'recipient_mobile_number' => ['required', 'string', 'max:32'],
            'full_address' => ['required', 'string', 'max:5000'],
            'barangay_id' => ['required', 'integer', 'exists:barangays,id'],
            'landmark' => ['nullable', 'string', 'max:2000'],
            'delivery_instructions' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'map_pin_confirmed' => ['required', 'accepted'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $barangay = Barangay::query()
            ->whereKey($validated['barangay_id'])
            ->where('is_active', true)
            ->whereHas('zones', function ($query): void {
                $query->where('is_active', true);
            })
            ->first();

        if (! $barangay) {
            throw ValidationException::withMessages([
                'barangay_id' => 'The selected barangay is not covered by an active delivery zone.',
            ]);
        }

        $address = DB::transaction(function () use ($profile, $validated, $barangay): CustomerAddress {
            $isDefault = (bool) ($validated['is_default'] ?? false);
            if ($isDefault) {
                $profile->addresses()->update(['is_default' => false]);
            }

            return CustomerAddress::create([
                'customer_profile_id' => $profile->id,
                'label' => $validated['label'] ?? null,
                'recipient_full_name' => trim($validated['recipient_full_name']),
                'recipient_mobile_number' => trim($validated['recipient_mobile_number']),
                'full_address' => trim($validated['full_address']),
                'barangay_id' => $barangay->id,
                'landmark' => $validated['landmark'] ?? null,
                'delivery_instructions' => $validated['delivery_instructions'] ?? null,
                'latitude' => round((float) $validated['latitude'], 6, PHP_ROUND_HALF_UP),
                'longitude' => round((float) $validated['longitude'], 6, PHP_ROUND_HALF_UP),
                'map_pin_confirmed_at' => now(),
                'is_default' => $isDefault,
            ]);
        });

        return response()->json([
            'address' => $address->load('barangay'),
        ], 201);
    }

    public function update(Request $request, CustomerAddress $address): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile && (int) $address->customer_profile_id === (int) $profile->id, 404);

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:64'],
            'recipient_full_name' => ['required', 'string', 'max:150'],
            'recipient_mobile_number' => ['required', 'string', 'max:32'],
            'full_address' => ['required', 'string', 'max:5000'],
            'barangay_id' => ['required', 'integer', 'exists:barangays,id'],
            'landmark' => ['nullable', 'string', 'max:2000'],
            'delivery_instructions' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'map_pin_confirmed' => ['required', 'accepted'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
        $barangay = Barangay::query()
            ->whereKey($validated['barangay_id'])
            ->where('is_active', true)
            ->whereHas('zones', fn ($query) => $query->where('is_active', true))
            ->first();

        if (! $barangay) {
            throw ValidationException::withMessages([
                'barangay_id' => 'The selected barangay is not covered by an active delivery zone.',
            ]);
        }

        DB::transaction(function () use ($profile, $address, $validated, $barangay): void {
            if ($validated['is_default'] ?? false) {
                $profile->addresses()->where('id', '<>', $address->id)->update(['is_default' => false]);
            }

            $address->update([
                'label' => $validated['label'] ?? null,
                'recipient_full_name' => trim($validated['recipient_full_name']),
                'recipient_mobile_number' => trim($validated['recipient_mobile_number']),
                'full_address' => trim($validated['full_address']),
                'barangay_id' => $barangay->id,
                'landmark' => $validated['landmark'] ?? null,
                'delivery_instructions' => $validated['delivery_instructions'] ?? null,
                'latitude' => round((float) $validated['latitude'], 6, PHP_ROUND_HALF_UP),
                'longitude' => round((float) $validated['longitude'], 6, PHP_ROUND_HALF_UP),
                'map_pin_confirmed_at' => now(),
                'is_default' => (bool) ($validated['is_default'] ?? $address->is_default),
            ]);
        });

        return response()->json(['address' => $address->refresh()->load('barangay')]);
    }

    public function setDefault(Request $request, CustomerAddress $address): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile && (int) $address->customer_profile_id === (int) $profile->id, 404);

        DB::transaction(function () use ($profile, $address): void {
            $profile->addresses()->update(['is_default' => false]);
            $address->update(['is_default' => true]);
        });

        return response()->json(['address' => $address->refresh()->load('barangay')]);
    }
}
