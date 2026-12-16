<?php

namespace App\Http\Controllers;

use App\Models\DeviceToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class DeviceTokenController extends Controller
{
    /**
     * Register an FCM device token for the authenticated user only.
     *
     * Never accepts arbitrary user IDs: the token is always bound to
     * $request->user()->id. Supports token rotation (upsert by fcm_token)
     * and multiple devices per user.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'fcm_token' => ['required', 'string', Rule::unique('device_tokens', 'fcm_token')->ignore($request->input('fcm_token'), 'fcm_token')],
            'device_id' => ['nullable', 'string', 'max:255'],
            'device_type' => ['required', 'string', 'in:web,android,ios'],
        ]);

        $deviceToken = DeviceToken::updateOrCreate(
            ['fcm_token' => $validated['fcm_token']],
            [
                'user_id' => $request->user()->id,
                'device_id' => $validated['device_id'] ?? null,
                'device_type' => $validated['device_type'],
                'last_used_at' => now(),
            ]
        );

        // If the token already existed but belonged to a different user
        // (token rotation / account switching), re-bind it to the current user.
        if ($deviceToken->user_id !== $request->user()->id) {
            $deviceToken->update([
                'user_id' => $request->user()->id,
                'device_id' => $validated['device_id'] ?? null,
                'device_type' => $validated['device_type'],
                'last_used_at' => now(),
            ]);
        }

        return response()->json([
            'message' => 'Device token registered.',
            'fcm_token' => $deviceToken->fcm_token,
        ]);
    }

    /**
     * Remove the current device token for the authenticated user (normal logout).
     * Only removes the specified fcm_token belonging to the current user — never
     * all devices, so other devices of the same user keep receiving notifications.
     */
    public function remove(Request $request)
    {
        $validated = $request->validate([
            'fcm_token' => ['required', 'string'],
        ]);

        DeviceToken::forUser($request->user()->id)
            ->where('fcm_token', $validated['fcm_token'])
            ->delete();

        return response()->json(['message' => 'Device token removed.']);
    }

    /**
     * Remove all device tokens for the authenticated user (account switch only).
     * Used when switching accounts to prevent stale tokens from receiving
     * notifications for a previous account. Callers must explicitly request this.
     */
    public function removeAll(Request $request)
    {
        DeviceToken::forUser($request->user()->id)->delete();

        return response()->json(['message' => 'All device tokens removed.']);
    }
}
