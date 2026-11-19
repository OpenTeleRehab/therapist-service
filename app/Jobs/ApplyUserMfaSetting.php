<?php

namespace App\Jobs;

use App\Services\MfaSettingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Apply the existing MFA settings to the given users (e.g. a newly created
 * therapist or PHC worker, or users whose location changed), using the same flow
 * as ApplyMfaSettings.
 */
class ApplyUserMfaSetting implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 30;

    protected array $userIds;

    /**
     * Create a new job instance.
     */
    public function __construct(array $userIds)
    {
        $this->userIds = array_values(array_unique($userIds));
    }

    /**
     * Execute the job.
     */
    public function handle(MfaSettingService $mfaSettingService): void
    {
        $users = $mfaSettingService->getUsers($this->userIds);

        if ($users->isEmpty()) {
            return;
        }

        $mfaSettingService->removeMfaForUsers($users);

        $allMfaSettings = $mfaSettingService->getMfaSettings();

        foreach ($users as $user) {
            $mfaSettings = $mfaSettingService->getMfaSettingsByUserType($allMfaSettings, $user->type);

            $mfa = $mfaSettingService->resolve($mfaSettings, $user);

            if (!$mfa) {
                continue;
            }

            $mfaSettingService->apply($user->email, $mfa);
        }
    }
}
