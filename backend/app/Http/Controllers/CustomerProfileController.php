<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        return response()->json([
            'profile' => $profile->load('user:id,name,email'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'mobile_number' => ['required', 'string', 'max:32'],
        ]);
        $profile->update([
            'full_name' => trim($data['full_name']),
            'mobile_number' => trim($data['mobile_number']),
        ]);
        $profile->user()->update(['name' => $profile->full_name]);

        return response()->json(['profile' => $profile->load('user:id,name,email')]);
    }
}
