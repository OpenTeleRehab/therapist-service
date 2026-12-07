<?php

namespace App\Http\Controllers;

use App\Helpers\KeycloakHelper;
use App\Http\Resources\ProfileResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use OpenApi\Spec as OA;

define("KEYCLOAK_USERS", env('KEYCLOAK_URL') . '/auth/admin/realms/' . env('KEYCLOAK_REAMLS_NAME') . '/users');

class ProfileController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Http\Resources\ProfileResource
     */
    #[OA\Operation\Get(
        path: '/api/user/profile',
        tags: ['Profile'],
        summary: 'User profile',
        operationId: 'userProfile',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getUserProfile(Request $request)
    {
        $user = Auth::user();
        $data = ['last_login' => KeycloakHelper::getAuthTime()];
        // Update enabled to true when first login.
        if (!$user->last_login) {
            $data['enabled'] = true;
        }

        if ($request->has('language_id')) {
            $data['language_id'] = $request->language_id;
        }

        $user->update($data);

        return new ProfileResource($user);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/user/update-password',
        tags: ['Profile'],
        summary: 'Update password',
        operationId: 'updatePassword',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'current_password',
                in: 'query',
                description: 'Current password',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'new_password',
                in: 'query',
                description: 'New password',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updatePassword(Request $request)
    {
        $user = Auth::user();
        $password = $request->input('current_password');
        $userResponse = KeycloakHelper::getLoginUser($user->email, $password);
        if ($userResponse->successful()) {
            // TODO: use own user token.
            $token = KeycloakHelper::getKeycloakAccessToken();
            $userUrl = KEYCLOAK_USERS . '/' . KeycloakHelper::getUserUuid();
            $newPassword = $request->input('new_password');
            $isCanSetPassword = KeycloakHelper::resetUserPassword(
                $token,
                $userUrl,
                $newPassword,
                false
            );

            if ($isCanSetPassword) {
                return ['success' => true];
            }

            return ['success' => false, 'message' => 'error_message.cannot_change_password'];
        }

        return ['success' => false, 'message' => 'error_message.wrong_password'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/user/update-information',
        tags: ['Profile'],
        summary: 'Update profile',
        operationId: 'updateProfile',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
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
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'profession_id',
                in: 'query',
                description: 'Profession id',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'show_guidance',
                in: 'query',
                description: 'Show guidance',
                required: true,
                schema: new OA\Schema(type: 'integer', enum: [0, 1]),
            ),
            new OA\Parameter(
                name: 'language_code',
                in: 'query',
                description: 'Language code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updateUserProfile(Request $request)
    {
        try {
            DB::transaction(function () use ($request) {
                $data = $request->all();

                $user = User::findOrFail(Auth::id());

                $user->update([
                    'first_name'    => $data['first_name'],
                    'last_name'     => $data['last_name'],
                    'language_id'   => $data['language_id'],
                    'profession_id' => $data['profession_id'],
                    'show_guidance' => $data['show_guidance'] ?? $user->show_guidance,
                    'notify_email'  => $data['notify_email'] ?? $user->notify_email,
                ]);

                KeycloakHelper::syncUserProfile($user, $data['language_code'] ?? null);
            });
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.user_update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function addNewChatRoom(Request $request)
    {
        try {
            $user = User::find($request['therapist_id']);
            $newChatRoom = $request->input('chat_room_id');
            $chatRooms = $user->chat_rooms ?? [];

            if (!in_array($newChatRoom, $chatRooms, true)) {
                $chatRooms[] = $newChatRoom;
                $user->chat_rooms = $chatRooms;
                $user->save();
            }
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.user_add_chat_room'];
    }

    /**
     * @return array
     */
    public function updateLastAccess()
    {
        try {
            $user = Auth::user();
            $user->update([
                'last_login' => KeycloakHelper::getAuthTime(),
                'enabled' => true,
            ]);
            return ['success' => true, 'message' => 'Successful'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Record a logout in the audit log, called by the web app right before it signs the user out of Keycloak.
     *
     * @return array
     */
    public function logout()
    {
        $user = Auth::user();

        activity()
            ->useLog('therapist_service')
            ->performedOn($user)
            ->causedBy($user)
            ->event('logout')
            ->withChanges(['attributes' => ['user_id' => $user->id]])
            ->log('logout');

        return ['success' => true];
    }

    /**
     * @param User $user
     * @return \Illuminate\Http\JsonResponse
     */
    public function turnOffGuidance(User $user)
    {
        $user->update([
            'show_guidance' => 1,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'success_message.turn_off_showing_guidance',
        ]);
    }
}
