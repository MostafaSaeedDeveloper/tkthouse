<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Api\V1\Auth\AuthResponses;
use App\Http\Controllers\Controller;
use App\Models\MobileDevice;
use App\Models\MobileNotificationPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Push device registration and notification preferences. A device token is stored encrypted and looked up by its
 * hash; it belongs to exactly one account (re-registering it on another account moves it), so a shared phone never
 * receives the previous customer's notifications.
 */
class DeviceController extends Controller
{
    use AuthResponses;

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['required', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'locale' => ['nullable', 'string', 'max:8', 'regex:/^[A-Za-z]{2}([_-][A-Za-z]{2})?$/'],
        ]);
        $user = $request->user();
        \App\Services\Account\AccountFreeze::ensureAllowed($user, \App\Services\Account\AccountFreeze::DEVICE);
        $perUser = MobileDevice::query()->where('user_id', $user->id)->active()->count();

        $device = MobileDevice::query()->firstOrNew(['token_hash' => MobileDevice::hashToken($data['token'])]);
        if (! $device->exists && $perUser >= 20) {
            // Keep the newest 19; very old installs are the likely dead ones.
            MobileDevice::query()->where('user_id', $user->id)->active()->orderBy('last_seen_at')->limit($perUser - 19)->update(['invalidated_at' => now()]);
        }
        $device->fill([
            'user_id' => $user->id,
            'token' => $data['token'],
            'platform' => $data['platform'],
            'app_version' => $data['app_version'] ?? $device->app_version,
            'locale' => isset($data['locale']) ? strtolower(substr($data['locale'], 0, 2)) : $device->locale,
            'personal_access_token_id' => $user->currentAccessToken()?->id,
            'last_seen_at' => now(),
            'invalidated_at' => null,
        ])->save();

        return response()->json(['message' => 'Device registered.', 'data' => ['id' => $device->id]], $device->wasRecentlyCreated ? 201 : 200)
            ->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);
        MobileDevice::query()->where('user_id', $request->user()->id)->where('token_hash', MobileDevice::hashToken($data['token']))->delete();

        return response()->json(['message' => 'Device removed.'])->header('Cache-Control', 'no-store');
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->preferencesResponse(MobileNotificationPreference::for($request->user()));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transactional' => ['sometimes', 'boolean'],
            'event_reminders' => ['sometimes', 'boolean'],
            'marketing' => ['sometimes', 'boolean'],
        ]);
        \App\Services\Account\AccountFreeze::ensureAllowed($request->user(), \App\Services\Account\AccountFreeze::PREFERENCES);
        $prefs = MobileNotificationPreference::for($request->user());
        $wasMarketing = (bool) $prefs->marketing;
        $prefs->fill($data);
        if (array_key_exists('marketing', $data)) {
            // Marketing is opt-in consent, recorded with its time; withdrawing it clears the record.
            $prefs->marketing_consented_at = $data['marketing'] ? ($wasMarketing ? $prefs->marketing_consented_at : now()) : null;
        }
        $prefs->save();

        return $this->preferencesResponse($prefs);
    }

    private function preferencesResponse(MobileNotificationPreference $prefs): JsonResponse
    {
        return response()->json(['data' => [
            'transactional' => (bool) $prefs->transactional,
            'event_reminders' => (bool) $prefs->event_reminders,
            'marketing' => (bool) $prefs->marketing,
            'marketing_consented_at' => $prefs->marketing_consented_at?->toIso8601String(),
            'push_available' => (bool) config('push.enabled'),
        ]])->header('Cache-Control', 'no-store');
    }
}
