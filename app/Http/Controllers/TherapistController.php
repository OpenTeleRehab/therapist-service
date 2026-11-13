<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;
use App\Helpers\CryptHelper;
use App\Helpers\KeycloakHelper;
use App\Helpers\RocketChatHelper;
use App\Http\Resources\PatientTherapistResource;
use App\Http\Resources\TherapistListResource;
use App\Http\Resources\TherapistOptionResource;
use App\Http\Resources\UserOptionResource;
use App\Http\Resources\PhcWorkerOptionResource;
use App\Models\Forwarder;
use App\Models\Transfer;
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

class TherapistController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Get(
        path: '/api/therapist',
        tags: ['Therapist'],
        summary: 'Lists all therapists',
        operationId: 'therapistList',
        security: [['oauth2_security' => []]],
        parameters: [
            new OA\Parameter(
                name: 'clinic_id',
                in: 'query',
                description: 'Clinic id',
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
        $info = [];

        if (isset($data['id'])) {
            $users = User::where('id', $data['id'])->get();
        } else {
            $query = User::query()->where('email', '!=', env('KEYCLOAK_BACKEND_USERNAME'))->where('type', User::TYPE_THERAPIST);

            if ($request->has('clinic_id')) {
                $query->where('clinic_id', $request->input('clinic_id'));
            }

            if ($request->has('country_id')) {
                $query->where('country_id', $request->input('country_id'));
            }

            if ($request->has('region_id')) {
                $query->where('region_id', $request->input('region_id'));
            }

            if ($request->has('province_id')) {
                $query->where('province_id', $request->input('province_id'));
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
                        } elseif ($filterObj->columnName === 'therapist_clinic' && $filterObj->value !== '') {
                            $query->where('clinic_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'region' && $filterObj->value !== '') {
                            $query->where('region_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'id') {
                            $query->where('identity', 'like', '%' . $filterObj->value . '%');
                        } elseif ($filterObj->columnName === 'therapist_profession') {
                            $query->where('profession_id', $filterObj->value);
                        } elseif ($filterObj->columnName === 'limit_patient') {
                            $query->where('limit_patient', $filterObj->value);
                        } else {
                            $query->where($filterObj->columnName, 'like', '%' . $filterObj->value . '%');
                        }
                    }
                });
            }

            $users = $query->paginate($data['page_size']);
            $info = [
                'current_page' => $users->currentPage(),
                'total_count' => $users->total()
            ];
        }
        return ['success' => true, 'data' => TherapistListResource::collection($users), 'info' => $info];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Post(
        path: '/api/therapist',
        tags: ['Therapist'],
        summary: 'Create therapist',
        operationId: 'createTherapist',
        security: [['oauth2_security' => []]],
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
                name: 'country',
                in: 'query',
                description: 'Country_id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'region_id',
                in: 'query',
                description: 'Region id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'province_id',
                in: 'query',
                description: 'Province id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'limit_patient',
                in: 'query',
                description: 'Limit patient',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'clinic',
                in: 'query',
                description: 'clinic_id',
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
                name: 'profession',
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
        $user = Auth::user();
        DB::beginTransaction();

        $email = $request->input('email');
        $phone = $request->input('phone');
        $dialCode = $request->input('dial_code');
        $firstName = $request->input('first_name');
        $lastName = $request->input('last_name');
        $limitPatient = $request->input('limit_patient');
        $language = $request->input('language_id');
        $profession = $request->input('profession');
        $countryIdentity = $request->input('country_identity');
        $clinicIdentity = $request->input('clinic_identity');
        $languageCode = $request->input('language_code');

        $therapist = User::create([
            'email' => $email,
            'phone' => $phone,
            'dial_code' => $dialCode,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'country_id' => $user->country_id,
            'limit_patient' => $limitPatient,
            'clinic_id' => $user->clinic_id,
            'language_id' => $language,
            'profession_id' => $profession,
            'province_id' => $user->province_id,
            'region_id' => $user->region_id
        ]);

        if (!$therapist) {
            return ['success' => false, 'message' => 'error_message.user_add'];
        }

        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::GADMIN_SERVICE))->get(env('GADMIN_SERVICE_URL') . '/get-organization', ['sub_domain' => env('APP_NAME')]);

        if ($response->successful()) {
            $organization = $response->json();
        } else {
            return ['success' => false, 'message' => 'error_message.organization_not_found'];
        }

        try {
            $userKeycloakUuid = $this->createKeycloakTherapist($therapist, $languageCode, User::GROUP_THERAPIST);

            // Create unique identity.
            $orgIdentity = str_pad($organization['id'], 4, '0', STR_PAD_LEFT);
            $identity = 'T' . $orgIdentity . $countryIdentity . $clinicIdentity .
                str_pad($therapist->id, 5, '0', STR_PAD_LEFT);

            // Create chat user.
            $updateData = $this->createChatUser($identity, $email, $lastName . ' ' . $firstName);

            $updateData['identity'] = $identity;
            $therapist->fill($updateData);
            $therapist->save();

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
            return ['success' => false, 'message' => $e->getMessage()];
        }

        DB::commit();

        return ['success' => true, 'message' => 'success_message.user_add'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    #[OA\Put(
        path: '/api/therapist/{id}',
        tags: ['Therapist'],
        summary: 'Update therapist',
        operationId: 'updateTherapist',
        security: [['oauth2_security' => []]],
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
                name: 'profession',
                in: 'query',
                description: 'Profession id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'country',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'region_id',
                in: 'query',
                description: 'Region id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'province_id',
                in: 'query',
                description: 'Province id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'clinic',
                in: 'query',
                description: 'clinic_id',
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
    public function update(Request $request, $id)
    {
        try {
            $user = User::findOrFail($id);
            $request->validate([
                'first_name' => 'required|string|max:255',
                'last_name' => 'required|string|max:255',
                'limit_patient' => 'required|integer',
            ]);
            $data = $request->all();
            $dataUpdate = [
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'],
                'dial_code' => $data['dial_code'],
            ];

            if (isset($data['language_id'])) {
                $dataUpdate['language_id'] = $data['language_id'];
            }
            if (isset($data['profession'])) {
                $dataUpdate['profession_id'] = $data['profession'];
            }
            if (isset($data['limit_patient'])) {
                $dataUpdate['limit_patient'] = $data['limit_patient'];
            }
            if (isset($data['language_code'])) {
                try {
                    $this->updateUserLocale($user->email, $data['language_code']);
                } catch (\Exception $e) {
                    return ['success' => false, 'message' => $e->getMessage()];
                }
            }

            $user->update($dataUpdate);

        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.user_update'];
    }

    /**
     * @param Request $request
     * @param \App\Models\User $user
     * @return array
     */
    #[OA\Post(
        path: '/api/therapist/updateStatus/{user}',
        tags: ['Therapist'],
        summary: 'Update user status',
        operationId: 'updateUserStatus',
        security: [['oauth2_security' => []]],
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

            if ($enabled && !$user->enabled) {
                $clinicService = Http::withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE),
                ])->get(env('ADMIN_SERVICE_URL') . "/clinic/{$user->clinic_id}/entities");

                if ($clinicService->failed()) {
                    return response()->json([
                        'message' => 'error_message.clinic_service_not_found'
                    ], 404);
                }

                $therapistLimit = $clinicService->json('data.therapist_limit');
                $therapistTotal = User::where('clinic_id', $user->clinic_id)
                ->where('type', User::TYPE_THERAPIST)
                ->activeOrNeverLoginUser()
                ->count();

                if ($therapistTotal >= $therapistLimit) {
                    return response()->json([
                        'message' => 'error_message.therapist_limit_reached'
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
                return ['success' => true, 'message' => 'success_message.user_update'];
            }
            return ['success' => false, 'message' => 'error_message.user_update'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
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

        $identity = $user['identity'];
        $countryId = $user['country_id'];
        $name = $user['last_name'] . ' ' . $user['first_name'];

        // Create access token, which we will serialize and send to the client.
        $token = new AccessToken(
            $twilioAccountSid,
            $twilioApiKey,
            $twilioApiSecret,
            3600,
            "$identity###$countryId###$name",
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
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function deleteByUserId(User $user, Request $request)
    {
        try {
            $countryCode = $request->input('country_code');
            $hardDelete = $request->boolean('hard_delete');
            $authUser = Auth::user();

            // Remove all active requests of patient transfer to other therapists
            Transfer::where('from_therapist_id', $user->id)->delete();

            // Decline all active requests of patient transfer from other therapists
            Transfer::where('to_therapist_id', $user->id)->update(['status' => Transfer::STATUS_DECLINED]);

            // Remove patients of therapist.
            Http::withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $countryCode),
                'country' => $countryCode,
            ])->post(env('PATIENT_SERVICE_URL') . '/patient/delete/by-therapist', [
                'therapist_id' => $user->id,
                'hard_delete' => $hardDelete,
                'user_id' => $authUser->admin_user_id,
                'user_type' => $authUser->user_type,
                'region_id' => $authUser->region_id,
                'province_id' => $authUser->province_id,
                'clinic_id' => $authUser->clinic_id,
                'phc_service_id' => $authUser->phc_service_id,
                'country_id' => $authUser->country_id,
            ]);

            // Remove own created libraries of therapist.
            Http::withToken(Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE))
                ->post(env('ADMIN_SERVICE_URL') . '/library/delete/by-therapist', [
                    'therapist_id' => $user->id,
                    'hard_delete' => $hardDelete,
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

            return ['success' => true, 'message' => 'success_message.therapist_delete'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteByClinicId(Request $request)
    {
        $clinicId = $request->input('clinic_id');
        $users = User::where('clinic_id', $clinicId)->get();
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

        return ['success' => true, 'message' => 'success_message.therapist_delete'];
    }

    /**
     * @param \App\Models\User $therapist
     * @param string $languageCode
     *
     * @return false|mixed|string
     * @throws \Exception
     */
    private static function createKeycloakTherapist($therapist, $languageCode, $group)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();

        if ($token) {
            try {
                $keycloakUsersResponse = Http::withToken($token)->get(KeycloakHelper::getUserUrl(), ['email' => $therapist->email, 'exact' => 'true']);
                $userExists = null;
                if ($keycloakUsersResponse->successful()) {
                    $userExists = $keycloakUsersResponse->json();
                }

                $data = [
                    'username' => $therapist->email,
                    'email' => $therapist->email,
                    'enabled' => true,
                    'firstName' => $therapist->first_name,
                    'lastName' => $therapist->last_name,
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
        return ['success' => true, 'data' => TherapistListResource::collection($users)];
    }

    /**
     * Find user ids by name, for internal filtering (e.g. treatment plan "created by").
     *
     * Not limited to therapists, to match therapist/by-ids which resolves any user type.
     * Matches "first last" and "last first", since the displayed name order depends on the language.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\JsonResponse JSON response containing the matching user ids.
     */
    public function findByName(Request $request)
    {
        $name = trim((string) $request->query('name', ''));

        if ($name === '') {
            return response()->json(['success' => true, 'data' => []], 200);
        }

        $search = '%' . $name . '%';
        $ids = User::where(function ($query) use ($search) {
            $query->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$search])
                ->orWhereRaw("CONCAT(last_name, ' ', first_name) LIKE ?", [$search]);
        })->pluck('id');

        return response()->json(['success' => true, 'data' => $ids], 200);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getById(Request $request)
    {
        $user = User::find($request->input('id'));
        return $user;
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Get(
        path: '/api/therapist/list/by-clinic-id',
        tags: ['Therapist'],
        summary: 'Lists all therapists by clinic',
        operationId: 'therapistListByClinic',
        security: [['oauth2_security' => []]],
        parameters: [
            new OA\Parameter(
                name: 'clinic_id',
                in: 'query',
                description: 'Clinic id',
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
    public function getByClinicId(Request $request)
    {
        $clinicId = $request->input('clinic_id') ?? Auth::user()->clinic_id;
        $users = User::where('clinic_id', $clinicId)->where('enabled', 1)->get();

        return ['success' => true, 'data' => TherapistOptionResource::collection($users)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Get(
        path: '/api/therapist/list/by-country-id',
        tags: ['Therapist'],
        summary: 'Lists all therapists by country',
        operationId: 'therapistListByCountry',
        security: [['oauth2_security' => []]],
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
        $users = User::where('country_id', $request->input('country_id'))->where('enabled', 1)->where('type', User::TYPE_THERAPIST)->get();

        return ['success' => true, 'data' => TherapistListResource::collection($users)];
    }

    /**
     * @param Request $request
     * @return mixed
     */
    public function getUsedProfession(Request $request)
    {
        $professionId = $request->input('profession_id');
        $therapists = User::where('profession_id', $professionId)->count();

        return $therapists > 0;
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteChatRoomById(Request $request)
    {
        $chatRoomId = $request->input('chat_room_id');
        $therapistId = $request->input('user_id');

        $therapist = User::where('id', $therapistId)->first();
        $chatRooms = $therapist['chat_rooms'];
        if (($key = array_search($chatRoomId, $chatRooms)) !== false) {
            unset($chatRooms[$key]);
        }

        $updateData['chat_rooms'] = $chatRooms;
        $therapist->fill($updateData);
        $therapist->save();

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
    public function getTherapistPatientLimit(Request $request)
    {
        $therapist = User::find($request['therapist_id']);
        return $therapist ? $therapist->limit_patient : 0;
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
    public function getPatientTherapistByIds(Request $request)
    {
        $ids = json_decode($request->input('ids', []));
        $users = User::whereIn('id', $ids)->get();

        return PatientTherapistResource::collection($users);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Get(
        path: '/api/therapist/option/list',
        tags: ['User'],
        summary: 'Lists all users for option list',
        operationId: 'userOptionList',
        security: [['oauth2_security' => []]],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getUserOptionList(Request $request)
    {
        $auth = Auth::user();
        $query = User::query();
        if ($auth->clinic_id) {
            $query->where('clinic_id', $auth->clinic_id);
        }
        if ($auth->phc_service_id) {
            $query->where('phc_service_id', $auth->phc_service_id);
        }
        $users = $query->where('enabled', 1)->get();

        return ['success' => true, 'data' => UserOptionResource::collection($users)];
    }

    /**
     * Get all therapists except backend user.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAllByCountry(Request $request)
    {
        $therapists = User::where('type', User::TYPE_THERAPIST)
            ->where('email', '!=', env('KEYCLOAK_BACKEND_USERNAME'))
            ->where('country_id', $request->input('country_id'))
            ->select('id', 'first_name', 'last_name')
            ->get();
        return response()->json(['data' => TherapistOptionResource::collection($therapists)], 200);
    }

    /**
     * Get PHC workers with accepted referrals.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getPhcWorkersWithAcceptedReferrals(Request $request)
    {
        $user = Auth::user();
        $query = User::where('type', User::TYPE_PHC_WORKER)->where('enabled', true);
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $request->header('country')),
            'country' => $request->header('country'),
        ])->get(env('PATIENT_SERVICE_URL') . '/patient/phc-worker-ids/by-therapist-id/' . $user->id);

        if (!$response->successful()) {
            return ['success' => true, 'data' => []];
        }

        $phcWorkerUserIds = data_get($response->json(), 'data', []);
        $query->whereIn('id', $phcWorkerUserIds);

        return [
            'success' => true,
            'data' => PhcWorkerOptionResource::collection($query->get()),
        ];
    }

    /**
     * Get therapists by region ids.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getByRegionIds(Request $request)
    {
        $regionIds = $request->input('region_ids');
        $therapists = User::whereIn('region_id', $regionIds)
            ->where('type', User::TYPE_THERAPIST)
            ->where('enabled', true)
            ->get();

        return ['success' => true, 'data' => TherapistOptionResource::collection($therapists)];
    }
}
