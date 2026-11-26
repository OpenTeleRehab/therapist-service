<?php

namespace App\Http\Controllers;

use App\Http\Resources\MessageResource;
use App\Models\Message;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client;
use OpenApi\Spec as OA;

class MessageController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/message',
        tags: ['Message'],
        summary: 'Lists all messages',
        operationId: 'messageList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'patient_id',
                in: 'query',
                description: 'Patient id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        $data = $request->all();
        $messages = Message::where('patient_id', $data['patient_id'])
            ->where('therapist_id', Auth::id())
            ->get();
        return ['success' => true, 'data' => MessageResource::collection($messages)];
    }

    /**
     * @return int
     */
    public function getTherapistMessage()
    {
        $monday = strtotime('monday this week');
        $sunday = strtotime('sunday this week');
        $startDate = date('Y-m-d', $monday);
        $endDate = date('Y-m-d', $sunday);

        $messages = Message::where('therapist_id', Auth::id())
            ->whereDate('sent_at', '>=', $startDate)
            ->whereDate('sent_at', '<=', $endDate)
            ->count();

        return ['success' => true, 'data' => $messages];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/message',
        tags: ['Message'],
        summary: 'Create message',
        operationId: 'createMessage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'patient_id',
                in: 'query',
                description: 'Patient id',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'message',
                in: 'query',
                description: 'Message',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'draft',
                in: 'query',
                description: 'Mark message as draft',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function store(Request $request)
    {
        Message::where('draft', true)
            ->where('patient_id', $request->input('patient_id'))
            ->where('therapist_id', Auth::id())
            ->delete();

        if (!empty($request->input('message'))) {
            $sent = null;
            if ($request->input('draft') === null) {
                try {
                    $twilio = new Client(env('SMS_SID'), env('SMS_TOKEN'));
                    $message = $twilio->messages->create('+' . $request->input('phone'),
                        ['body' => $request->input('message'), 'from' => env('SMS_PHONE_NUMBER')]
                    );
                    $sent = $message->errorMessage ? null : Carbon::now();
                } catch (TwilioException $e) {
                    Log::error('Twilio: ' . $e->getMessage());
                    return ['success' => false, 'message' => 'SMS service error.'];
                }
            }

            Message::create([
                'patient_id' => $request->input('patient_id'),
                'therapist_id' => Auth::id(),
                'message' => $request->input('message'),
                'sent_at' => $sent,
                'draft' => $request->input('draft'),
            ]);
        }

        return ['success' => true, 'message' => 'success_message.message_add'];
    }
}
