<?php

namespace App\Jobs;

use App\Helpers\KeycloakHelper;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Facades\Activity;

class ProcessUserDeletion implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    protected string $entityName;
    protected int $entityId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $entityName, int $entityId)
    {
        $this->entityName = $entityName;
        $this->entityId = $entityId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Disable activity logging
        Activity::disableLogging();

        $entityColumnMap = [
            'country' => 'country_id',
            'region' => 'region_id',
            'province' => 'province_id',
            'rehab_service' => 'clinic_id',
            'phc_service' => 'phc_service_id',
        ];

        $column = $entityColumnMap[$this->entityName];

        $users = User::where($column, $this->entityId)->get();
        $deletedCount = 0;

        $users->each(function ($user) use (&$deletedCount) {
            $token = KeycloakHelper::getKeycloakAccessToken();

            try {
                $keycloakId = KeycloakHelper::findUserIdByEmail($token, $user->email);
            } catch (RequestException $e) {
                // Keycloak could not be asked: keep the user, as before.
                Log::warning("Could not look up Keycloak user for email: {$user->email}");
                return;
            }

            if ($keycloakId) {
                KeycloakHelper::deleteUser($token, $keycloakId);
            } else {
                Log::warning("No user found in Keycloak for email: {$user->email}");
            }

            $user->delete();

            $deletedCount++;
        });

        // Re-enable activity logging
        Activity::enableLogging();

        Log::info('Successfully deleted ' . $deletedCount . ' therapists belonging to ' . $this->entityName . ' id ' . $this->entityId);
    }
}
