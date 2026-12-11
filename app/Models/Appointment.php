<?php

namespace App\Models;

use App\Exceptions\AppointmentOverlapCheckException;
use App\Notifications\Appointment as AppointmentNotification;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Appointment extends Model
{
    use HasFactory, LogsActivity;

    const STATUS_INVITED = 'invited';
    const STATUS_ACCEPTED = 'accepted';
    const STATUS_REJECTED = 'rejected';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_UPDATED = 'updated';

    // Long enough for the check, the call to the patient service (5s timeout) and the save with its notification.
    const OVERLAP_LOCK_SECONDS = 30;
    const OVERLAP_LOCK_WAIT_SECONDS = 10;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'requester_id',
        'recipient_id',
        'requester_status',
        'recipient_status',
        'start_date',
        'end_date',
        'note',
        'unread',
        'type',
    ];

    /**
     * The attributes that should be cast to native types.
     * This format will be used when the model is serialized to an array or JSON
     *
     * @var array
     */
    protected $casts = [
        'start_date' => 'datetime:Y-m-d H:i:s',
        'end_date' => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * Exclude appointments that either participant has cancelled or rejected.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive(Builder $query): Builder
    {
        $inactiveStatuses = [self::STATUS_CANCELLED, self::STATUS_REJECTED];

        return $query->whereNotIn('requester_status', $inactiveStatuses)
            ->whereNotIn('recipient_status', $inactiveStatuses);
    }

    /**
     * Count the health workers' appointments with patients in the patient service.
     * Fails closed: an answer that cannot be read is an error, never "no overlap".
     *
     * @param \DateTimeInterface|string $startDate
     * @param \DateTimeInterface|string $endDate
     * @param integer $requesterId
     * @param integer $recipientId
     * @param string|null $country Picks the patient service: the VN one is a deployment of its own.
     *
     * @return integer
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException
     */
    public static function countPatientServiceOverlap($startDate, $endDate, $requesterId, $recipientId, $country): int
    {
        try {
            $response = Http::timeout(5)->withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country),
                'country' => $country,
            ])->get(env('PATIENT_SERVICE_URL') . '/appointment/count/overlap', [
                'start_date' => Carbon::parse($startDate)->format('Y-m-d H:i:s'),
                'end_date' => Carbon::parse($endDate)->format('Y-m-d H:i:s'),
                'requester_id' => $requesterId,
                'recipient_id' => $recipientId,
            ]);
        } catch (\Throwable $e) {
            throw new AppointmentOverlapCheckException('Patient service overlap check failed: ' . $e->getMessage(), 0, $e);
        }

        $count = data_get($response->json(), 'data');

        if (!$response->successful() || !is_numeric($count)) {
            throw new AppointmentOverlapCheckException('Patient service overlap check failed with status ' . $response->status());
        }

        return (int) $count;
    }

    /**
     * Run the overlap check and the save that follows it while no other request of this service books either health
     * worker, so two requests at once cannot both pass the check.
     * The patient service books patients on its own, so a request there can still race one here.
     *
     * @param integer $requesterId
     * @param integer $recipientId
     * @param callable $callback
     *
     * @return mixed What the callback returns.
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException When another booking holds the lock for too long.
     */
    public static function withOverlapLock($requesterId, $recipientId, callable $callback)
    {
        // Always taken in the same order, so two requests cannot each hold the lock the other waits for.
        $keys = array_values(array_unique([
            'appointment-overlap:user:' . $requesterId,
            'appointment-overlap:user:' . $recipientId,
        ]));
        sort($keys);

        $locks = [];
        try {
            foreach ($keys as $key) {
                $lock = Cache::lock($key, self::OVERLAP_LOCK_SECONDS);
                $lock->block(self::OVERLAP_LOCK_WAIT_SECONDS);
                $locks[] = $lock;
            }

            return $callback();
        } catch (LockTimeoutException $e) {
            throw new AppointmentOverlapCheckException('Timed out waiting for the appointment overlap lock', 0, $e);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Bootstrap the model and its traits.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        self::created(function ($appointment) {
            $recipient = User::find($appointment->recipient_id);

            try {
                $recipient->notify(new AppointmentNotification($appointment, Appointment::STATUS_INVITED));
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }
        });
    }

    /**
     * Get the options for activity logging.
     *
     * @return \Spatie\Activitylog\Support\LogOptions
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->logExcept(['id', 'created_at', 'updated_at', 'recipient_id', 'requester_id']);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
