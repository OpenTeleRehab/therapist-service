<?php

namespace App\Http\Controllers;

use App\Helpers\KeycloakHelper;
use App\Http\Requests\CreateFirebaseTokenRequest;
use App\Http\Requests\DeleteFirebaseTokenRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Models\Device;
use App\Models\Forwarder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(LoginRequest $request)
    {
        $response = KeycloakHelper::getLoginUser($request->input('email'), $request->input('password'));

        if ($response->successful()) {
            return response()->json([
                'success' => true,
                'data' => json_decode($response->body(), true),
            ]);
        }

        // Only this is a verdict on the account. An outage, a rate limit or a changed client secret answers 503, so the
        // app keeps its session instead of signing out every health worker.
        if ($response->json('error') === 'invalid_grant') {
            return response()->json(['success' => false]);
        }

        return response()->json(['success' => false], 503);
    }

    /**
     * @param ForgotPasswordRequest $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function forgotPassword(ForgotPasswordRequest $request)
    {
        $response = KeycloakHelper::forgetUserPassword($request->input('email'));

        if ($response) {
            return response()->json([
                'success' => true,
                'message' => 'common.check_email_description',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'common.sent_email_error',
        ]);
    }

    /**
     * @param CreateFirebaseTokenRequest $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function createFirebaseToken(CreateFirebaseTokenRequest $request)
    {
        $user = Auth::user();

        $fcmToken = $request->input('firebase_token');
        $deviceId = $request->input('device_id');
        $voipToken = $request->input('voip_token');

        // Create or update the device record with the new token and device ID.
        Device::updateOrCreate([
            'device_id' => $deviceId,
        ], [
            'user_id' => $user->id,
            'fcm_token' => $fcmToken,
            'voip_token' => $voipToken,
        ]);

        // Delete any other device records with the same token or device ID that do not belong to the current user.
        Device::whereNot('user_id', $user->id)
            ->where(function ($query) use ($fcmToken, $deviceId, $voipToken) {
                $query->where('fcm_token', $fcmToken)
                    ->orWhere('device_id', $deviceId);

                if ($voipToken) {
                    $query->orWhere('voip_token', $voipToken);
                }
            })
            ->delete();

        // A device id can change (e.g. a reinstall) while the PushKit token stays: one device, one VoIP token.
        if ($voipToken) {
            Device::where('voip_token', $voipToken)
                ->whereNot('device_id', $deviceId)
                ->update(['voip_token' => null]);
        }

        // Delete the existing device tokens with the same FCM token or device ID in the patient service to prevent duplicates.
        try {
            Http::withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE),
            ])
            ->delete(env('PATIENT_SERVICE_URL') . '/auth/delete-firebase-token', [
                'firebase_token' => $fcmToken,
                'device_id' => $deviceId,
                'voip_token' => $voipToken,
            ]);

            Http::withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, strtoupper(config('settings.vn_country_iso'))),
                'country' => strtoupper(config('settings.vn_country_iso')),
            ])
            ->delete(env('PATIENT_SERVICE_URL') . '/auth/delete-firebase-token', [
                'firebase_token' => $fcmToken,
                'device_id' => $deviceId,
                'voip_token' => $voipToken,
            ]);
        } catch (\Exception $e) {
            Log::error('Error deleting existing device tokens', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'data' => ['firebase_token' => $fcmToken],
        ]);
    }

    /**
     * @param DeleteFirebaseTokenRequest $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function deleteFirebaseToken(Request $request)
    {
        $fcmToken = $request->input('firebase_token');
        $deviceId = $request->input('device_id');
        $voipToken = $request->input('voip_token');

        Device::where('fcm_token', $fcmToken)
            ->orWhere('device_id', $deviceId)
            ->when($voipToken, fn ($query) => $query->orWhere('voip_token', $voipToken))
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'common.delete_firebase_token_success',
        ]);
    }
}
