<?php

namespace App\Notifications;

use App\Broadcasting\FcmChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

class AccountDisabled extends Notification
{
    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [FcmChannel::class];
    }

    /**
     * Data only, so nothing is shown by the system: the app checks the account and tells the user itself.
     *
     * @return void
     */
    public function toFcm(object $notifiable)
    {
        $deviceTokens = $notifiable->devices()->pluck('fcm_token')->filter()->values()->all();

        if (empty($deviceTokens)) {
            return;
        }

        $message = CloudMessage::new()
            ->withData(['event_type' => 'account_disabled'])
            ->withApnsConfig(ApnsConfig::fromArray([
                'headers' => [
                    'apns-push-type' => 'background',
                    'apns-priority' => '5',
                ],
                'payload' => [
                    'aps' => ['content-available' => 1],
                ],
            ]))
            ->withAndroidConfig(AndroidConfig::fromArray(['priority' => 'high']));

        try {
            app(Messaging::class)->sendMulticast($message, $deviceTokens);
        } catch (Throwable $e) {
            // The account is already refused: the app signs out at its next request.
            Log::warning('Account disabled push failed', ['error' => $e->getMessage()]);
        }
    }
}
