<?php

namespace App\Notifications;

use App\Broadcasting\FcmChannel;
use App\Helpers\ApnsService;
use App\Helpers\CallTokenService;
use App\Helpers\TranslationHelper;
use App\Models\Device;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;

class Chat extends Notification
{
    use Queueable;

    private ?string $rid;
    private string $title;
    private string $body;
    private bool $translatable;
    // Chat user id of who sent the message: a call start's room
    private ?string $senderChatUserId;

    /**
     * Create a new notification instance.
     */
    public function __construct(?string $id, ?string $rid, string $title, string $body, bool $translatable, ?string $senderChatUserId = null)
    {
        $this->id = $id;
        $this->rid = $rid;
        $this->title = $title;
        $this->body = $body;
        $this->translatable = $translatable;
        $this->senderChatUserId = $senderChatUserId;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [FcmChannel::class];
    }

    /**
     * Push notification to specific customer.
     *
     * @param Messaging $messaging
     * @throws \Kreait\Firebase\Exception\FirebaseException
     * @throws \Kreait\Firebase\Exception\MessagingException
     *
     * @return void
     */
    public function toFcm(object $notifiable)
    {
        // Initialize firebase messaging.
        $messaging = app(Messaging::class);

        // Create the message.
        // Every call status goes as data: the app handles it (an ended or busy one takes the call off the system
        // call screen), and as an alert iOS showed the raw status, also with the app open.
        if (str_starts_with($this->body, 'jitsi_call')) {
            $message = CloudMessage::new()
                ->withData([
                    '_id' => $this->id,
                    'rid' => $this->rid,
                    'title' => $this->title,
                    'body' => $this->body,
                    'channelId' => 'fcm_call_channel',
                ])
                ->withApnsConfig(
                    ApnsConfig::fromArray([
                        'headers' => [
                            'apns-expiration' => (string) (time() + 60), // iOS expire time (unix timestamp)
                            'apns-push-type' => 'background',
                            'apns-priority' => '5',
                            'apns-topic' => '',
                        ],
                        'payload' => [
                            'aps' => [
                                'badge' => 1,
                                'content-available' => 1,
                            ],
                        ],
                    ]),
                )
                ->withAndroidConfig(
                    AndroidConfig::fromArray([
                        'ttl' => '60s', // expires in 60 seconds
                        'priority' => 'high',
                    ]),
                );
        } else {
            // In the recipient's language, not that of the signed-in user who sent the message.
            $translations = TranslationHelper::getRecipientTranslations($notifiable->language_id, 'patient_app');
            $body = $this->body;
            if ($this->translatable) {
                $body = $translations[$this->body] ?? $this->body;
            }

            $message = CloudMessage::new()
                ->withNotification([
                    // Just the sender's name when translations couldn't be loaded, rather than dropping the push.
                    'title' => str_replace('${name}', $this->title, $translations['chat_message.notification.title'] ?? '${name}'),
                    'body' => $body,
                ])
                ->withApnsConfig(
                    ApnsConfig::fromArray([
                        'headers' => [
                            'apns-priority' => '10',
                        ],
                        'payload' => [
                            'aps' => [
                                'badge' => 1,
                            ],
                        ],
                    ]),
                )
                ->withAndroidConfig(
                    AndroidConfig::fromArray([
                        'priority' => 'high',
                    ]),
                );

            // The room the app opens when the notification is tapped. Never add a `body` here: store versions of the
            // old app take a push whose data has one as an incoming call.
            if (filled($this->rid)) {
                $message = $message->withData([
                    'event_type' => 'chat_message',
                    'rid' => $this->rid,
                ]);
            }
        }

        $devices = $notifiable->devices;

        // An iOS device with a VoIP token rings from that push; the silent FCM one would ring it a second
        // time. FCM still goes when APNs didn't take it, so the call can ring the old way.
        if (ApnsService::isCallStart($this->body)) {
            $callToken = $devices->contains(fn (Device $device) => filled($device->voip_token))
                ? $this->callToken($notifiable)
                : null;
            $devices = $devices->reject(fn (Device $device) => $this->sendVoipCall($device, $callToken));
        }

        // Get device tokens.
        $deviceTokens = $devices->pluck('fcm_token')->toArray();

        if (count($deviceTokens) === 0) {
            if ($notifiable->devices->isEmpty()) {
                Log::info('No device FCM tokens found for user', ['user_id' => $notifiable->id]);
            }

            return;
        }

        // Send to multiple tokens.
        $report = $messaging->sendMulticast($message, $deviceTokens);

        if ($report->hasFailures()) {
            foreach ($report->failures()->getItems() as $failure) {
                Log::error($failure->error()->getMessage().PHP_EOL);
            }
        }
    }

    /**
     * @param Device $device
     * @param string|null $callToken
     *
     * @return bool Whether APNs accepted a VoIP push for the call.
     */
    private function sendVoipCall(Device $device, ?string $callToken): bool
    {
        if (!$device->voip_token) {
            return false;
        }

        $data = [
            '_id' => $this->id,
            'rid' => $this->rid,
            'title' => $this->title,
            'body' => $this->body,
        ];

        if ($callToken !== null) {
            $data['call_token'] = $callToken;
        }

        $result = app(ApnsService::class)->sendCall($device->voip_token, $data);

        if ($result === ApnsService::RESULT_INVALID_TOKEN) {
            $device->update(['voip_token' => null]);
        }

        return $result === ApnsService::RESULT_SENT;
    }

    /**
     * A token to join the call with straight from the lock screen, where the app has no session to fetch one. Only
     * for a real call between the two: the sender and the recipient must be the two users of the room `rid`.
     *
     * @param object $notifiable
     *
     * @return string|null
     */
    private function callToken(object $notifiable): ?string
    {
        if (!CallTokenService::isDirectRoomOf($this->rid, $this->senderChatUserId, $notifiable->chat_user_id)) {
            Log::warning('VoIP push sent without a call token: sender and recipient are not the users of the room', [
                'rid' => $this->rid,
                'sender_chat_user_id' => $this->senderChatUserId,
                'recipient_id' => $notifiable->id,
            ]);

            return null;
        }

        try {
            return app(CallTokenService::class)->create($notifiable, $this->senderChatUserId, CallTokenService::PUSH_TTL);
        } catch (\Throwable $e) {
            Log::error('VoIP push sent without a call token: it could not be made', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
