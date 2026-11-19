<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Helpers\CryptHelper;
use App\Models\User;

define('ROCKET_CHAT_LOGIN_URL', env('ROCKET_CHAT_URL') . '/api/v1/login');
define('ROCKET_CHAT_LOGOUT_URL', env('ROCKET_CHAT_URL') . '/api/v1/logout');
define('ROCKET_CHAT_CREATE_ROOM_URL', env('ROCKET_CHAT_URL') . '/api/v1/im.create');
define('ROCKET_CHAT_CREATE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.create');
define('ROCKET_CHAT_UPDATE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.update');
define('ROCKET_CHAT_DELETE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.delete');
define('ROCKET_CHAT_GET_ADMIN_ROOM_URL', env('ROCKET_CHAT_URL') . '/api/v1/rooms.adminRooms.getRoom');

class RocketChatHelper
{
    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/authentication/login
     * @param string $username
     * @param string $password
     *
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function login($username, $password)
    {
        $response = Http::asJson()->post(ROCKET_CHAT_LOGIN_URL, [
            'user' => $username,
            'password' => $password
        ]);
        if ($response->successful()) {
            $result = $response->json();
            return [
                'userId' => $result['data']['userId'],
                'authToken' => $result['data']['authToken'],
            ];
        }
        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/authentication/logout
     * @param string $userId
     * @param string $authToken
     *
     * @return bool
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function logout($userId, $authToken)
    {
        $response = Http::asJson()->withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId,
        ])->asJson()->post(ROCKET_CHAT_LOGOUT_URL);
        if ($response->successful()) {
            return true;
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/im/messages
     * @param string $therapist  The therapist identity
     * @param string $username   The patient identity
     *
     * @return mixed|null
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function createChatRoom($therapist_identity, $patient_identity)
    {
        $therapist = User::where('identity', $therapist_identity)->first();
        $therapistAuth = self::login($therapist->identity, CryptHelper::decrypt($therapist->chat_password));
        $authToken = $therapistAuth['authToken'];
        $userId = $therapistAuth['userId'];
        $response = Http::withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId,
        ])->asJson()->post(ROCKET_CHAT_CREATE_ROOM_URL, ['username' => $patient_identity]);

        // Always logout to clear local login token on completion.
        self::logout($userId, $authToken);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'] ? $result['room']['rid'] : null;
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/create
     * @param array $payload
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function createUser($payload)
    {
        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
        ])->asJson()->post(ROCKET_CHAT_CREATE_USER_URL, $payload);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'] ? $result['user']['_id'] : null;
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/update
     * @param string $userId
     * @param array $data
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function updateUser($userId, $data)
    {
        $payload = [
            'userId' => $userId,
            'data' => $data
        ];

        try {
            $response = Http::withHeaders([
                'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
                'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
                'X-2fa-Code' => hash('sha256', getenv('ROCKET_CHAT_ADMIN_PASSWORD')),
                'X-2fa-Method' => 'password'
            ])->asJson()->post(ROCKET_CHAT_UPDATE_USER_URL, $payload);

            $json = $response->json();

            if (!$response->successful()) {
                if (!empty($json['errorType']) && $json['errorType'] === 'error-invalid-user') {
                    Log::info("RocketChat userId '{$userId}' not found. Skipping update.");
                    return false;
                }
                $response->throw();
            }

            return $json['success'] ?? false;
        } catch (\Exception $e) {
            Log::error("RocketChat exception for userId '{$userId}': " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/delete
     * @param string $userId
     *
     * @return bool|mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function deleteUser($userId)
    {
        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
        ])->asJson()->post(ROCKET_CHAT_DELETE_USER_URL, ['userId' => $userId, 'confirmRelinquish' => true]);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'];
        }

        $response->throw();
    }

    /**
     * The chat user ids of a direct room, looked up as the admin. Used while sending a call's push, so it answers
     * quickly and never throws: empty when it isn't a direct room or Rocket.Chat can't say.
     *
     * @param string $room_id
     *
     * @return array
     */
    public static function getDirectRoomUserIds($room_id)
    {
        try {
            $response = Http::withHeaders([
                'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
                'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
            ])->connectTimeout(1)->timeout(2)->asJson()->get(ROCKET_CHAT_GET_ADMIN_ROOM_URL, ['rid' => $room_id]);
        } catch (\Throwable $e) {
            Log::error('Rocket.Chat room lookup failed', ['rid' => $room_id, 'error' => $e->getMessage()]);

            return [];
        }

        $room = $response->successful() ? $response->json() : null;

        return ($room['t'] ?? null) === 'd' ? ($room['uids'] ?? []) : [];
    }
}
