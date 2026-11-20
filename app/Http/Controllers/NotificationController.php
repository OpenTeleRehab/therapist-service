<?php

namespace App\Http\Controllers;

use App\Helpers\CountryHelper;
use App\Notifications\NewPatient;
use App\Events\NewPatientNotification;
use App\Models\Forwarder;
use App\Models\User;
use App\Notifications\Chat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void|null
     */
    public function pushNotification(Request $request)
    {
        $identity = $request->input('identity');
        $id = $request->input('_id');
        $rid = $request->input('rid');
        $title = $request->input('title');
        $body = $request->input('body');
        $translatable = $request->boolean('translatable');
        $senderChatUserId = $this->senderChatUserId($request);

        if (preg_match('/^PHC[0-9]/', $identity)) {
            $user = User::where('identity', $request->input('identity'))->firstOrFail();

            try {
                $user->notify(new Chat($id, $rid, $title, $body, $translatable, $senderChatUserId));
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }
        }

        if (preg_match('/^P[0-9]/', $identity)) {
            // The gateway sends patient requests to the country's own patient service (e.g. VN) by this header:
            // without it the patient isn't found there and gets no push.
            $countryIsoCode = $request->header('country') ?: CountryHelper::getIsoCodeById(Auth::user()?->country_id);

            Http::withToken(Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $countryIsoCode))->withHeaders([
                'country' => $countryIsoCode,
            ])->get(env('PATIENT_SERVICE_URL') . '/push-notification', [
                ...$request->except('sender_chat_user_id'),
                'sender_chat_user_id' => $senderChatUserId,
            ]);
        }
    }

    /**
     * The chat user who sent the message, whose room a call start joins. Another service forwarding the push
     * (as the backend user) passes on who sent it to them; nobody else can name the sender.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return string|null
     */
    private function senderChatUserId(Request $request): ?string
    {
        $user = Auth::user();

        if (!$user) {
            return null;
        }

        $backendUsername = env('KEYCLOAK_BACKEND_USERNAME');

        // Patients often have no email: an unset username mustn't make them the backend
        if (filled($backendUsername) && $user->email === $backendUsername) {
            return $request->get('sender_chat_user_id');
        }

        return $user->chat_user_id;
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function newPatientNotification(Request $request)
    {
        foreach ($request->input('therapist_ids') as $therapistId) {
            $therapist = User::find($therapistId);
            $patientFirstName = $request->input('patient_first_name');
            $patientLastName = $request->input('patient_last_name');
            if ($therapist) {
                $therapist->notify(new NewPatient($patientFirstName, $patientLastName));
                event(new NewPatientNotification($therapistId, $patientFirstName, $patientLastName));
            }
        }

        return ['success' => true];
    }
}
