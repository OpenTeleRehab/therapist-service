<?php

namespace App\Http\Controllers;

use App\Helpers\CryptHelper;
use App\Helpers\KeycloakHelper;
use App\Helpers\RocketChatHelper;
use App\Http\Resources\PatientPhcWorkerResource;
use App\Http\Resources\PhcWorkerListResource;
use App\Http\Resources\PhcWorkerOptionResource;
use App\Http\Resources\PhcWorkerResource;
use App\Http\Resources\TherapistOptionResource;
use App\Models\Forwarder;
use App\Models\TreatmentPlan;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Twilio\Jwt\AccessToken;
use Twilio\Jwt\Grants\VideoGrant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Models\Transfer;
use App\Models\Appointment;
use App\Models\Device;
use OpenApi\Spec as OA;

class PhcWorkerController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/phc-workers',
        tags: ['PhcWorker'],
        summary: 'Lists all phc workers',
        operationId: 'phcWorkerList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'phc_service_id',
                in: 'query',
                description: 'PHC Service id',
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

        if (isset($data['id'])) {
            $users = User::where('id', $data['id'])->get();
        } else {
            $query = User::query()->where('email', '!=', env('KEYCLOAK_BACKEND_USERNAME'))->where('type', User::TYPE_PHC_WORKER);

            if ($request->has('country_id')) {
                $query->where('country_id', $request->input('country_id'));
            }

            if ($request->has('province_id')) {
                $query->where('province_id', $request->input('province_id'));
            }

            if ($request->has('phc_service_id')) {
                $query->where('phc_service_id', $request->input('phc_service_id'));
            }

            if (isset($data['user_type']) && $data['user_type'] === User::ADMIN_GROUP_REGIONAL_ADMIN) {
                $userRegionIds = json_decode(Auth::user()->region_ids, true);
                $query->whereIn('region_id', $userRegionIds);
            }

            if (isset($data['user_type']) && $data['user_type'] === User::ADMIN_GROUP_ORGANIZATION_ADMIN) {
                if (isset($data['search_value'])) {
                    $query->where(function ($query) use ($data) {
                        $query->where('identity', 'like', '%' . $data['search_value'] . '%');
                    });
                }
            } else {
                if (isset($data['search_value'])) {
                    $query->where(function ($query) use ($data) {
                        $query->where('identity', 'like', '%' . $data['search_value'] . '%')
                            ->orWhere('first_name', 'like', '%' . $data['search_value'] . '%')
                            ->orWhere('last_name', 'like', '%' . $data['search_value'] . '%')
                            ->orWhere('email', 'like', '%' . $data['search_value'] . '%');
                    });
                }
            }

            if (isset($data['filters'])) {
                $filters = $request->input('filters');
                $query->where(function ($query) use ($filters) {
                    foreach ($filters as $filter) {
                        $filterObj = json_decode($filter);
                        $excludedColumns = ['assigned_patients'];
                        if (in_array($filterObj->columnName, $excludedColumns)) {
                            continue;
                        } elseif ($filterObj->columnName === 'status') {
                            $query->where('enabled', $filterObj->value);
                        } elseif ($filterObj->columnName === 'last_login') {
                            $dates = explode(' - ', $filterObj->value);
                            $startDate = date_create_from_format('d/m/Y', $dates[0]);
                            $endDate = date_create_from_format('d/m/Y', $dates[1]);
                            $startDate->format('Y-m-d');
                            $endDate->format('Y-m-d');
                            $query->whereDate('last_login', '>=', $startDate)
                                ->whereDate('last_login', '<=', $endDate);
                        } elseif ($filterObj->columnName === 'country' && $filterObj->value !== '') {
                            $query->where('country_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'id') {
                            $query->where('identity', 'like', '%' . $filterObj->value . '%');
                        } elseif ($filterObj->columnName === 'phc_worker_profession') {
                            $query->where('profession_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'region') {
                            $query->where('region_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'phc_service') {
                            $query->where('phc_service_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'limit_patient') {
                            $query->where('limit_patient', $filterObj->value);
                        } else {
                            $query->where($filterObj->columnName, 'like', '%' . $filterObj->value . '%');
                        }
                    }
                });
            }

            $users = $query->paginate($data['page_size']);
        }

        return response()->json(['data' => PhcWorkerListResource::collection($users), 'current_page' => $users->currentPage(), 'total_count' => $users->total()]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/phc-workers',
        tags: ['PhcWorker'],
        summary: 'Create phc worker',
        operationId: 'createPhcWorker',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'email',
                in: 'query',
                description: 'Email',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'limit_patient',
                in: 'query',
                description: 'Limit patient',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'profession_id',
                in: 'query',
                description: 'Profession id',
                required: false,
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
    public function store(Request $request)
    {
        $request->validate([
            'email' => 'required|email|unique:users,email',
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'limit_patient' => 'required|integer',
        ],
        [
            'email.unique' => 'error_message.email_exists',
        ]);

        $email = $request->input('email');
        $phone = $request->input('phone');
        $dialCode = $request->input('dial_code');
        $firstName = $request->input('first_name');
        $lastName = $request->input('last_name');
        $limitPatient = $request->input('limit_patient');
        $languageId = $request->input('language_id');
        $professionId = $request->input('profession_id');
        $languageCode = $request->input('language_code');
        $user = Auth::user();
        DB::beginTransaction();
        $phcWorker = User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone,
            'dial_code' => $dialCode,
            'country_id' => $user->country_id,
            'region_id' => $user->region_id,
            'province_id' => $user->province_id,
            'limit_patient' => $limitPatient,
            'phc_service_id' => $user->phc_service_id,
            'type' => User::TYPE_PHC_WORKER,
            'profession_id' => $professionId,
            'language_id' => $languageId,
        ]);

        if (!$phcWorker) {
            return response()->json(['message' => 'error_message.phc_worker_create']);
        }

        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::GADMIN_SERVICE))->get(env('GADMIN_SERVICE_URL') . '/get-organization', ['sub_domain' => env('APP_NAME')]);

        if ($response->successful()) {
            $organization = $response->json();
        } else {
            return response()->json(['message' => 'error_message.organization_not_found']);
        }

        try {
            $userKeycloakUuid = $this->createKeycloakPhcWorker($phcWorker, $languageCode, User::GROUP_PHC_WORKER);
            $countryIdentity = $request->input('country_identity');
            $phcServiceIdentity = $request->input('phc_service_identity');
            // Create unique identity.
            $orgIdentity = str_pad($organization['id'], 4, '0', STR_PAD_LEFT);
            $identity = 'PHC' . $orgIdentity . $countryIdentity . $phcServiceIdentity .
                str_pad($phcWorker->id, 5, '0', STR_PAD_LEFT);

            // Create chat user.
            $updateData = $this->createChatUser($identity, $email, $lastName . ' ' . $firstName);

            $updateData['identity'] = $identity;
            $phcWorker->fill($updateData);
            $phcWorker->save();
            $federatedDomains = array_map(fn($d) => strtolower(trim($d)), explode(',', env('FEDERATED_DOMAINS', '')));
            $lowerCaseEmail = strtolower($email);
            if (Str::endsWith($lowerCaseEmail, $federatedDomains)) {
                $emailSendingData = [
                    'subject' => 'Welcome to OpenTeleRehab',
                    'name' => $lastName . ' ' . $firstName,
                    'link' => env('REACT_APP_BASE_URL')
                ];

                Mail::send('federatedUser.mail', $emailSendingData, function ($message) use ($email, $emailSendingData) {
                    $message->to($email)
                        ->subject($emailSendingData['subject']);
                });
            } else {
                $this->sendEmailToNewUser($userKeycloakUuid);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()]);
        }

        DB::commit();

        return response()->json(['message' => 'success_message.phc_worker_create'], 201);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/phc-workers/{id}',
        tags: ['Phc Worker'],
        summary: 'Update phc worker',
        operationId: 'updatePhcWorker',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'language_code',
                in: 'query',
                description: 'Language code',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'limit_patient',
                in: 'query',
                description: 'Limit patient',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'profession_id',
                in: 'query',
                description: 'Profession id',
                required: false,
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
    public function update(Request $request, $id)
    {
        try {
            $user = User::findOrFail($id);
            $request->validate([
                'first_name' => 'required|string|max:255',
                'last_name' => 'required|string|max:255',
                'limit_patient' => 'required|integer',
            ]);
            $dataUpdate = [
                'first_name' => $request->input('first_name'),
                'last_name' => $request->input('last_name'),
                'limit_patient' => $request->input('limit_patient'),
                'phone' => $request->input('phone'),
                'dial_code' => $request->input('dial_code'),
                'profession_id' => $request->input('profession_id'),
                'language_id' => $request->input('language_id'),
            ];
            if ($request->has('language_code')) {
                try {
                    $this->updateUserLocale($user->email, $request->input('language_code'));
                } catch (\Exception $e) {
                    return response()->json(['message' => $e->getMessage()], 500);
                }
            }

            $user->update($dataUpdate);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        return response()->json(['message' => 'success_message.phc_worker_update'], 200);
    }

    /**
     * @param Request $request
     * @param \App\Models\User $user
     * @return \Illuminate\Http\JsonResponse
     */
    #[OA\Operation\Post(
        path: '/api/phc-workers/updateStatus/{user}',
        tags: ['PhcWorker'],
        summary: 'Update user status',
        operationId: 'updateUserStatus',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                description: 'User id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'enabled',
                in: 'query',
                description: 'Enabled',
                required: true,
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
    public function updateStatus(Request $request, User $user)
    {
        try {
            $enabled = $request->boolean('enabled');

            // Only check limit when trying to enable user
            if ($enabled && !$user->enabled) {
                $phcService = Http::withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE),
                ])->get(env('ADMIN_SERVICE_URL') . "/phc-services/{$user->phc_service_id}/entities");

                if ($phcService->failed()) {
                    return response()->json([
                        'message' => 'error_message.phc_service_not_found'
                    ], 404);
                }

                $phcWorkerLimit = $phcService->json('data.phc_worker_limit');
                $phcWorkerTotal = User::where('phc_service_id', $user->phc_service_id)
                ->where('type', User::TYPE_PHC_WORKER)
                ->activeOrNeverLoginUser()
                ->count();

                if ($phcWorkerTotal >= $phcWorkerLimit) {
                    return response()->json([
                        'message' => 'error_message.phc_worker_limit_reached'
                    ], 422);
                }
            }

            $token = KeycloakHelper::getKeycloakAccessToken();
            $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $user->email;

            $user->update(['enabled' => $enabled]);

            $response = Http::withToken($token)->get($userUrl);
            $keyCloakUsers = $response->json();
            $url = KeycloakHelper::getUserUrl() . '/' . $keyCloakUsers[0]['id'];

            $userUpdated = Http::withToken($token)
                ->put($url, ['enabled' => $enabled]);

            if ($userUpdated) {
                return response()->json(['message' => 'success_message.phc_worker_update_status'], 200);
            }
            return response()->json(['message' => 'error_message.phc_worker_update_status'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * @param Request $request
     *
     * @return array
     */
    public function getCallAccessToken(Request $request)
    {
        $twilioAccountSid = env('TWILIO_ACCOUNT_SID');
        $twilioApiKey = env('TWILIO_API_KEY');
        $twilioApiSecret = env('TWILIO_API_KEY_SECRET');

        $user = Auth::user();

        // Create access token, which we will serialize and send to the client.
        $token = new AccessToken(
            $twilioAccountSid,
            $twilioApiKey,
            $twilioApiSecret,
            3600,
            $user['identity'] . '_' . $user['country_id'],
        );

        // Create Video grant.
        $videoGrant = new VideoGrant();
        $videoGrant->setRoom($request->room_id);

        // Add grant to token.
        $token->addGrant($videoGrant);

        return ['success' => true, 'token' => $token->toJWT()];
    }

    /**
     * @param \App\Models\User $user
     *
     * @return array
     */
    public function deleteByUserId(User $user, Request $request)
    {
        try {
            $countryCode = $request->input('country_code');
            $hardDelete = $request->boolean('hard_delete');
            $authUser = Auth::user();
            // Remove all active requests of patient transfer to other phc workers
            Transfer::where('from_therapist_id', $user->id)->delete();

            // Decline all active requests of patient transfer from other phc workers
            Transfer::where('to_therapist_id', $user->id)->update(['status' => Transfer::STATUS_DECLINED]);

            // Remove user appointments.
            Appointment::where('requester_id', $user->id)->orWhere('recipient_id', $user->id)->delete();

            // Remove user devices.
            Device::where('user_id', $user->id)->delete();

            // Remove patients of phc worker.
            Http::withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $countryCode),
                'country' => $countryCode,
            ])->post(env('PATIENT_SERVICE_URL') . '/patient/delete/by-phc-worker', [
                'phc_worker_id' => $user->id,
                'hard_delete' => $hardDelete,
                'user_id' => $authUser->admin_user_id,
                'user_type' => $authUser->user_type,
                'region_id' => $authUser->region_id,
                'province_id' => $authUser->province_id,
                'clinic_id' => $authUser->clinic_id,
                'phc_service_id' => $authUser->phc_service_id,
                'country_id' => $authUser->country_id,
            ]);

            // Remove own created treatment preset.
            TreatmentPlan::where('created_by', $user->id)->delete();

            $token = KeycloakHelper::getKeycloakAccessToken();

            $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $user->email;
            $response = Http::withToken($token)->get($userUrl);

            if ($response->successful()) {
                $keyCloakUsers = $response->json();
                if (!empty($keyCloakUsers)) {
                    KeycloakHelper::deleteUser($token, $keyCloakUsers[0]['id']);
                } else {
                    Log::warning("No user found in Keycloak for email: {$user->email}");
                }

                $user->delete();
            }

            return response()->json(['message' => 'success_message.phc_worker_delete'], 200);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteByPhcServiceId(Request $request)
    {
        $phcServiceId = $request->input('phc_service_id');
        $users = User::where('phc_service_id', $phcServiceId)->get();
        if (count($users) > 0) {
            foreach ($users as $user) {
                $token = KeycloakHelper::getKeycloakAccessToken();

                $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $user->email;
                $response = Http::withToken($token)->get($userUrl);

                if ($response->successful()) {
                    $keyCloakUsers = $response->json();

                    KeycloakHelper::deleteUser($token, $keyCloakUsers[0]['id']);
                    $user->delete();
                }
            }
        }

        return ['success' => true, 'message' => 'success_message.phc_worker_delete'];
    }

    /**
     * @param \App\Models\User $phcWorker
     * @param string $languageCode
     *
     * @return false|mixed|string
     * @throws \Exception
     */
    private static function createKeycloakPhcWorker($phcWorker, $languageCode, $group)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        if ($token) {
            try {
                $keycloakUsersResponse = Http::withToken($token)->get(KeycloakHelper::getUserUrl(), ['email' => $phcWorker->email, 'exact' => 'true']);
                $userExists = null;
                if ($keycloakUsersResponse->successful()) {
                    $userExists = $keycloakUsersResponse->json();
                }

                $data = [
                    'username' => $phcWorker->email,
                    'email' => $phcWorker->email,
                    'enabled' => true,
                    'firstName' => $phcWorker->first_name,
                    'lastName' => $phcWorker->last_name,
                    'attributes' => [
                        'locale' => [$languageCode ?: '']
                    ],
                ];

                if ($userExists && count($userExists) > 0) {
                    $userKeycloakUuid = $userExists[0]['id'];

                    $updateResponse = Http::withToken($token)
                        ->withHeaders(['Content-Type' => 'application/json'])
                        ->put(KeycloakHelper::getUserUrl() . '/' . $userKeycloakUuid, $data);

                    if ($updateResponse->successful()) {
                        return $userKeycloakUuid;
                    }
                } else {
                    $response = Http::withToken($token)->withHeaders([
                        'Content-Type' => 'application/json'
                    ])->post(KeycloakHelper::getUserUrl(), $data);


                    if ($response->successful()) {
                        $createdUserUrl = $response->header('Location');
                        $lintArray = explode('/', $createdUserUrl);
                        $userKeycloakUuid = end($lintArray);
                        $isCanAssignUserToGroup = self::assignUserToGroup($token, $createdUserUrl, $group);
                        if ($isCanAssignUserToGroup) {
                            return $userKeycloakUuid;
                        }
                    }
                }
                throw new \Exception('Failed to create Keycloak user');
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        }
        throw new \Exception('no_token');
    }

    /**
     * @param string $token
     * @param string $userUrl
     * @param string $userGroup
     * @param false $isUnassigned
     *
     * @return bool
     */
    private static function assignUserToGroup($token, $userUrl, $userGroup, $isUnassigned = false)
    {
        $userGroups = KeycloakHelper::getUserGroup($token);
        $url = $userUrl . '/groups/' . $userGroups[$userGroup];
        if ($isUnassigned) {
            $response = Http::withToken($token)->delete($url);
        } else {
            $response = Http::withToken($token)->put($url);
        }
        if ($response->successful()) {
            return true;
        }
        return false;
    }

    /**
     * @param string $username
     * @param string $email
     * @param string $name
     *
     * @return array
     * @throws \Exception
     */
    private static function createChatUser($username, $email, $name)
    {
        $password = bin2hex(random_bytes(16));
        $chatUser = [
            'name' => $name,
            'email' => $email,
            'username' => $username,
            'password' => $password,
            'joinDefaultChannels' => false,
            'verified' => true,
            'active' => false
        ];
        $chatUserId = RocketChatHelper::createUser($chatUser);
        if (is_null($chatUserId)) {
            throw new \Exception('error_message.create_chat_user');
        }
        return [
            'chat_user_id' => $chatUserId,
            'chat_password' => CryptHelper::encrypt($password)
        ];
    }

    /**
     * @param int $userId
     *
     * @return \Illuminate\Http\Client\Response
     */
    public static function sendEmailToNewUser($userId)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        $url = KeycloakHelper::getUserUrl() . '/' . $userId . KeycloakHelper::getExecuteEmailUrl();
        $response = Http::withToken($token)->put($url, ['UPDATE_PASSWORD']);

        return $response;
    }

    /**
     * @param User $user
     *
     * @return mixed
     */
    public function resendEmailToUser(User $user)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        $response = Http::withToken($token)->withHeaders([
            'Content-Type' => 'application/json'
        ])->get(KeycloakHelper::getUserUrl(), [
            'username' => $user->email,
        ]);

        if ($response->successful()) {
            $userUid = $response->json()[0]['id'];
            $isCanSend = self::sendEmailToNewUser($userUid);

            if ($isCanSend) {
                return ['success' => true, 'message' => 'success_message.resend_email'];
            }
        }

        return ['success' => false, 'message' => 'error_message.cannot_resend_email'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getByIds(Request $request)
    {
        $users = User::whereIn('id', json_decode($request->input('ids', [])))->get();
        return ['success' => true, 'data' => PhcWorkerListResource::collection($users)];
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getById(Request $request)
    {
        $user = User::find($request->input('id'));

        return response()->json([
            'success' => true,
            'data' => new PhcWorkerResource($user),
        ]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/phc-workers/list/by-phc-service-id',
        tags: ['PhcWorker'],
        summary: 'Lists all phc workers by phc service',
        operationId: 'phcWorkerListByPhcService',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'phc_service_id',
                in: 'query',
                description: 'PHC service id',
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
    public function getByPhcServiceId(Request $request)
    {
        $phcServiceId = $request->input('phc_service_id') ?? Auth::user()->phc_service_id;
        $users = User::where('phc_service_id', $phcServiceId)->where('enabled', 1)->get();

        return ['success' => true, 'data' => PhcWorkerOptionResource::collection($users)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/phc-workers/list/by-country-id',
        tags: ['PhcWorker'],
        summary: 'Lists all phc workers by country',
        operationId: 'phcWorkerListByCountry',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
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
    public function getByCountryId(Request $request)
    {
        $users = User::where('country_id', $request->input('country_id'))->where('enabled', 1)->where('type', User::TYPE_PHC_WORKER)->get();

        return ['success' => true, 'data' => PhcWorkerListResource::collection($users)];
    }

    /**
     * @param Request $request
     * @return mixed
     */
    public function getUsedProfession(Request $request)
    {
        $professionId = $request->input('profession_id');
        $phcWorkers = User::where('profession_id', $professionId)->count();

        return $phcWorkers > 0;
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteChatRoomById(Request $request)
    {
        $chatRoomId = $request->input('chat_room_id');
        $phcWorkerId = $request->input('user_id');

        $phcWorker = User::where('id', $phcWorkerId)->first();
        $chatRooms = $phcWorker['chat_rooms'];
        if (($key = array_search($chatRoomId, $chatRooms)) !== false) {
            unset($chatRooms[$key]);
        }

        $updateData['chat_rooms'] = $chatRooms;
        $phcWorker->fill($updateData);
        $phcWorker->save();

        return ['success' => true, 'message' => 'success_message.deleted_chat_rooms'];
    }

    /**
     * @param string $email
     * @param string $languageCode
     *
     * @return bool
     * @throws \Exception
     */
    private function updateUserLocale($email, $languageCode)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();
        if ($token) {
            try {
                $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $email;
                $response = Http::withToken($token)->get($userUrl);
                $keyCloakUsers = $response->json();
                 if (empty($keyCloakUsers)) {
                    throw new \Exception("User not found in Keycloak");
                }
                $user = $keyCloakUsers[0];
                $url = KeycloakHelper::getUserUrl() . '/' . $user['id'];
                $user['attributes']['locale'] = [$languageCode];
                $response = Http::withToken($token)->put($url, $user);

                return $response->successful();
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        }

        throw new \Exception('no_token');
    }

    /**
     * @param Request $request
     * @return int
     */
    public function getPhcWorkerPatientLimit(Request $request)
    {
        $phcWorker = User::find($request['phc_worker_id']);
        return $phcWorker ? $phcWorker->limit_patient : 0;
    }

    /**
     * @param Request $request
     *
     * @return mixed
     */
    public function getPatientByPhoneNumber(Request $request)
    {
        $phone = $request->input('phone');
        $patientId = $request->input('patient_id');

        $existedPhoneOnGlobalDb = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE),
        ])->get(env('PATIENT_SERVICE_URL') . '/patient/count/by-phone-number', [
            'phone' => $phone,
            'patientId' => $patientId
        ]);

        $existedPhoneOnVN = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, config('settings.vn_country_iso')),
            'country' => config('settings.vn_country_iso')
        ])->get(env('PATIENT_SERVICE_URL') . '/patient/count/by-phone-number', [
            'phone' => $phone,
            'patientId' => $patientId
        ]);

        if (!empty($existedPhoneOnGlobalDb) && $existedPhoneOnGlobalDb->successful()) {
            $patientData = $existedPhoneOnGlobalDb->json();
        }

        if (!empty($existedPhoneOnVN) && $existedPhoneOnVN->successful()) {
            $patientDataVN = $existedPhoneOnVN->json();
        }

        $data = 0;

        if ($patientData > 0 || $patientDataVN > 0) {
            $data = 1;
        }

        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function getPatientPhcWorkerByIds(Request $request)
    {
        $ids = json_decode($request->input('ids', []));
        $users = User::whereIn('id', $ids)->get();

        return PatientPhcWorkerResource::collection($users);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function countPhcWorkerByPhcService(Request $request)
    {
        $phcServiceId = $request->input('phc_service_id');
        $phcWorkerTotal = User::where('phc_service_id', $phcServiceId)
            ->where('type', User::TYPE_PHC_WORKER)
            ->activeOrNeverLoginUser()
            ->count();

        return [
            'data' => $phcWorkerTotal
        ];
    }

    /**
     * Get all PHC workers for internal.
     *
     * This method retrieves all users with type `GROUP_PHC_WORKER`
     * and returns their `id`, `first_name`, and `last_name`.
     *
     * @return \Illuminate\Http\JsonResponse JSON response containing PHC workers.
     */
    public function getAll()
    {
        $phcWorkers = User::where('type', User::GROUP_PHC_WORKER)
            ->select('id', 'first_name', 'last_name')
            ->get();

        return response()->json(['data' => $phcWorkers], 200);
    }

    /**
     * Find PHC worker ids by name, for internal filtering (e.g. patient list "referred by").
     *
     * Matches "first last" and "last first", since the displayed name order depends on the language.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\JsonResponse JSON response containing the matching PHC worker ids.
     */
    public function findByName(Request $request)
    {
        $name = trim((string) $request->query('name', ''));

        if ($name === '') {
            return response()->json(['success' => true, 'data' => []], 200);
        }

        $search = '%' . $name . '%';
        $ids = User::where('type', User::GROUP_PHC_WORKER)
            ->where(function ($query) use ($search) {
                $query->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$search])
                    ->orWhereRaw("CONCAT(last_name, ' ', first_name) LIKE ?", [$search]);
            })
            ->pluck('id');

        return response()->json(['success' => true, 'data' => $ids], 200);
    }

    /**
     * Get therapists who have referral with PHC worker patient.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getReferralTherapists(Request $request)
    {
        $user = Auth::user();
        $query = User::where('type', User::TYPE_THERAPIST)->where('enabled', true);
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
            'country' => $request->header('country'),
        ])->get(env('PATIENT_SERVICE_URL') . '/patient/therapist-ids/by-phc-worker-id/' . $user->id);

        if (!$response->successful()) {
            return ['success' => true, 'data' => []];
        }

        $therapistUserIds = data_get($response->json(), 'data', []);
        $query->whereIn('id', $therapistUserIds);

        return [
            'success' => true,
            'data' => TherapistOptionResource::collection($query->get()),
        ];
    }
}
