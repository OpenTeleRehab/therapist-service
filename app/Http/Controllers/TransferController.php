<?php

namespace App\Http\Controllers;

use App\Helpers\RocketChatHelper;
use App\Helpers\TranslationHelper;
use App\Http\Resources\TransferResource;
use App\Models\Forwarder;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use App\Notifications\Transfer as TransferNotification;
use Illuminate\Support\Facades\Log;

class TransferController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return array
     */
    public function index()
    {
        $transfers = Transfer::where('from_therapist_id', Auth::id())
            ->orWhere('to_therapist_id', Auth::id())
            ->get();

        return ['success' => true, 'data' => TransferResource::collection($transfers)];
    }

    /**
     * Display a listing of the resource.
     *
     * @return array
     */
    public function retrieve(Request $request)
    {
        $userId = $request->input('user_id');
        $status = $request->input('status');
        $therapist_type = $request->input('therapist_type');

        $transfers = Transfer::where('from_therapist_id', $userId)
            ->where('status', $status)
            ->when($therapist_type, function ($query, $therapist_type) {
                $query->where('therapist_type', $therapist_type);
            })
            ->get();

        return ['success' => true, 'data' => TransferResource::collection($transfers)];
    }


    /**
     * Store a newly created resource in storage.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function store(Request $request)
    {
        $therapistType = $request->input('therapist_type');
        $uniqueFields = [
            'patient_id' => $request->input('patient_id'),
            'from_therapist_id' => $request->input('from_therapist_id'),
            'therapist_type' => $therapistType,
        ];
        if ($therapistType === Transfer::SUPPLEMENTARY_THERAPIST) {
            $uniqueFields['to_therapist_id'] = $request->input('to_therapist_id');
        }
        $transfer = Transfer::updateOrCreate($uniqueFields, [
            'patient_id' => $request->input('patient_id'),
            'clinic_id' => $request->input('clinic_id'),
            'phc_service_id' => $request->input('phc_service_id'),
            'from_therapist_id' => $request->input('from_therapist_id'),
            'to_therapist_id' => $request->input('to_therapist_id'),
            'therapist_type' => $therapistType,
            'status' => Transfer::STATUS_INVITED,
        ]);

        $translations = TranslationHelper::getTranslations($transfer->from_therapist?->language_id);
        $sender = $transfer->from_therapist->last_name . ' ' . $transfer->from_therapist->first_name;

        $title = $translations['transfer.invitation.title'];
        $body = str_replace('${sender_name}', $sender, $translations['transfer.invitation.body']);

        try {
            $transfer->to_therapist->notify(new TransferNotification($title, $body));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.transfer_invited'];
    }

    /**
     * @param Request $request
     * @param Transfer $transfer
     * @return array|\Illuminate\Http\JsonResponse
     * @throws \Illuminate\Http\Client\ConnectionException
     */
    public function accept(Request $request, Transfer $transfer)
    {
        $user = Auth::user();
        $patientId = $transfer->patient_id;
        $toTherapist = $transfer->to_therapist;
        $fromTherapist = $transfer->from_therapist;

        // Validate therapist and patient match
        if ($toTherapist->id !== Auth::id()) {
            return response()->json([
                'error' => 'Unauthorized: You are not assigned as the receiving therapist for this transfer.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (!in_array($user->type, [User::TYPE_THERAPIST, User::TYPE_PHC_WORKER])) {
            return ['success' => false, 'message' => 'success_message.transfer_fail'];
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
            'country' => $request->header('country'),
            'int-therapist-user-id' => $user->id,
            'int-clinic-id' => $user->clinic_id,
            'int-phc-service-id' => $user->phc_service_id,
            'int-country-id' => $user->country_id,
            'int-province-id' => $user->province_id,
            'int-region-id' => $user->region_id,
            'int-user-type' => $user->type,
        ])->post(env('PATIENT_SERVICE_URL') . '/patient/transfer-to-therapist/' . $patientId, [
            'therapist_id' => $toTherapist->id,
            'new_chat_rooms' => $toTherapist->chat_rooms ?? [],
            'chat_rooms' => $fromTherapist->chat_rooms ?? [],
            'therapist_type' => $transfer['therapist_type'],
            'auth_user_type' => $user->type,
        ]);

        if ($response->successful()) {
            if ($transfer['therapist_type'] === 'supplementary') {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
                    'country' => $request->header('country'),
                ])->get(env('PATIENT_SERVICE_URL') . '/patient/id/' . $patientId);

                if (!$response->successful()) {
                    abort(422, 'patient.not_found');
                }

                $patientData = $response->json();

                $otherUserId = $user->type === User::TYPE_THERAPIST
                    ? $patientData['phc_worker_id']
                    : $patientData['therapist_id'];

                $otherUser = User::find($otherUserId);

                if ($otherUser) {
                    RocketChatHelper::createChatRoom(
                        $toTherapist->identity,
                        $otherUser->identity,
                    );
                }
                $translations = TranslationHelper::getTranslations($transfer->from_therapist?->language_id);
                $sender = $transfer->to_therapist->last_name . ' ' . $transfer->to_therapist->first_name;

                $title = $translations['transfer.accepted.title'] ?? '';
                $body = str_replace('${sender_name}', $sender, $translations['transfer.accepted.body'] ?? '');

                try {
                    $transfer->from_therapist->notify(new TransferNotification($title, $body));
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }
            } else if ($user->type === User::TYPE_THERAPIST) {

                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
                    'country' => $request->header('country'),
                ])->get(env('PATIENT_SERVICE_URL') . '/patient/phc-worker-ids/by-therapist-id/' . $toTherapist->id);

                $phcWorkerIds = [];

                if ($response->successful()) {
                    $phcWorkerIds = (array) data_get($response->json(), 'data', []);
                }

                foreach ($phcWorkerIds as $phcWorkerId) {
                    if (!$phcWorker = User::find($phcWorkerId)) {
                        continue;
                    }

                    RocketChatHelper::createChatRoom($toTherapist->identity, $phcWorker->identity);
                }
            } else if ($user->type === User::TYPE_PHC_WORKER) {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
                    'country' => $request->header('country'),
                ])->get(env('PATIENT_SERVICE_URL') . '/patient/therapist-ids/by-phc-worker-id/' . $toTherapist->id);

                $translations = TranslationHelper::getTranslations($transfer->from_therapist?->language_id);
                $sender = $transfer->to_therapist->last_name . ' ' . $transfer->to_therapist->first_name;

                $title = $translations['transfer.accepted.title'];
                $body = str_replace('${sender_name}', $sender, $translations['transfer.accepted.body']);

                try {
                    $transfer->from_therapist->notify(new TransferNotification($title, $body));
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }

                $therapistIds = [];

                if ($response->successful()) {
                    $therapistIds = (array) data_get($response->json(), 'data', []);
                }

                foreach ($therapistIds as $therapistId) {
                    if (!$therapist = User::find($therapistId)) {
                        continue;
                    }

                    RocketChatHelper::createChatRoom($toTherapist->identity, $therapist->identity);
                }
            }

            $transfer->delete();

            return ['success' => true, 'message' => 'success_message.transfer_accepted'];
        }

        return ['success' => false, 'message' => 'success_message.transfer_fail'];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function decline(Transfer $transfer)
    {
        $transfer->update(['status' => Transfer::STATUS_DECLINED]);

        $translations = TranslationHelper::getTranslations($transfer->from_therapist?->language_id);
        $sender = $transfer->to_therapist->last_name . ' ' . $transfer->to_therapist->first_name;

        $title = $translations['transfer.declined.title'];
        $body = str_replace('${sender_name}', $sender, $translations['transfer.declined.body']);

        try {
            $transfer->from_therapist->notify(new TransferNotification($title, $body));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.transfer_rejected'];
    }

    /**
     * @param Transfer $transfer
     * @return array
     */
    public function destroy(Transfer $transfer)
    {
        $transfer->delete();
        return ['success' => true, 'message' => 'success_message.transfer_deleted'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function deleteByPatient(Request $request)
    {
        Transfer::where('patient_id', $request->input('patient_id'))->delete();

        return ['success' => true, 'message' => 'success_message.transfer_deleted'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function getNumberOfActiveTransfers(Request $request)
    {
        $therapistId = $request->input('therapist_id');

        $count = Transfer::where('status', Transfer::STATUS_INVITED)
            ->where(function ($query) use ($therapistId) {
                $query->where('from_therapist_id', $therapistId)
                    ->orWhere('to_therapist_id', $therapistId);
            })
            ->count();

        return ['success' => true, 'data' => $count];
    }
}
