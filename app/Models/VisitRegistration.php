<?php

namespace App\Models;

use App\Casts\ApplicationDateTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitRegistration extends Model
{
    use HasFactory;

    public const SOURCE_RESERVATION = 'reservation';

    public const SOURCE_WALK_IN = 'walk_in';

    public const ATTENDANCE_NOT_ARRIVED = 'not_arrived';

    public const ATTENDANCE_ARRIVED = 'arrived';

    public const QUEUE_WAITING = 'waiting';

    public const QUEUE_CALLED = 'called';

    public const QUEUE_SKIPPED = 'skipped';

    public const QUEUE_IN_SERVICE = 'in_service';

    public const QUEUE_COMPLETED = 'completed';

    public const QUEUE_CANCELLED = 'cancelled';

    public const QUEUE_NO_SHOW = 'no_show';

    public const SOURCES = [self::SOURCE_RESERVATION, self::SOURCE_WALK_IN];

    public const ATTENDANCE_STATUSES = [self::ATTENDANCE_NOT_ARRIVED, self::ATTENDANCE_ARRIVED];

    public const QUEUE_STATUSES = [
        self::QUEUE_WAITING,
        self::QUEUE_CALLED,
        self::QUEUE_SKIPPED,
        self::QUEUE_IN_SERVICE,
        self::QUEUE_COMPLETED,
        self::QUEUE_CANCELLED,
        self::QUEUE_NO_SHOW,
    ];

    /** States that still represent an active registration identity. */
    public const ACTIVE_QUEUE_STATUSES = [
        self::QUEUE_WAITING,
        self::QUEUE_CALLED,
        self::QUEUE_SKIPPED,
        self::QUEUE_IN_SERVICE,
    ];

    protected $primaryKey = 'id_registrasi';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id_registrasi',
        'id_pasien',
        'id_dokter',
        'doctor_practice_schedule_id',
        'id_rme',
        'service_date',
        'session_start_at',
        'session_end_at',
        'queue_number',
        'source',
        'keluhan_awal',
        'attendance_status',
        'queue_status',
        'queue_positioned_at',
        'reserved_at',
        'checked_in_at',
        'called_at',
        'skipped_at',
        'started_at',
        'completed_at',
        'cancelled_at',
        'no_show_at',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'session_start_at' => ApplicationDateTime::class,
            'session_end_at' => ApplicationDateTime::class,
            'reserved_at' => ApplicationDateTime::class,
            'checked_in_at' => ApplicationDateTime::class,
            'called_at' => ApplicationDateTime::class,
            'skipped_at' => ApplicationDateTime::class,
            'started_at' => ApplicationDateTime::class,
            'completed_at' => ApplicationDateTime::class,
            'cancelled_at' => ApplicationDateTime::class,
            'no_show_at' => ApplicationDateTime::class,
            'queue_positioned_at' => ApplicationDateTime::class,
            'queue_number' => 'integer',
        ];
    }

    public function isExpiredReservation(): bool
    {
        return $this->source === self::SOURCE_RESERVATION
            && $this->attendance_status === self::ATTENDANCE_NOT_ARRIVED
            && $this->session_end_at !== null
            && $this->session_end_at <= now(config('app.timezone'));
    }

    /**
     * Queue rows relevant to a live operational list. Historical in-service
     * rows remain visible because silently expiring an active examination would
     * break its clinical lifecycle; all other states must still be in-session.
     */
    public function scopeActiveAt(
        Builder $query,
        CarbonInterface $at,
        bool $keepHistoricalInService = true,
        bool $includeUpcoming = false,
    ): Builder {
        return $query->where(function (Builder $active) use ($at, $keepHistoricalInService, $includeUpcoming) {
            if ($keepHistoricalInService) {
                $active->where('queue_status', self::QUEUE_IN_SERVICE)->orWhere(function (Builder $session) use ($at, $includeUpcoming) {
                    $this->constrainToActiveSession($session, $at, $includeUpcoming);
                });

                return;
            }

            $this->constrainToActiveSession($active, $at, $includeUpcoming);
        });
    }

    public function isInOpenSession(?CarbonInterface $at = null): bool
    {
        $at ??= now(config('app.timezone'));

        return $this->service_date->toDateString() <= $at->toDateString()
            && $this->session_start_at <= $at
            && $this->session_end_at > $at;
    }

    public function isCancellationEligible(): bool
    {
        return $this->source === self::SOURCE_RESERVATION
            && $this->attendance_status === self::ATTENDANCE_NOT_ARRIVED
            && $this->queue_status === self::QUEUE_WAITING
            && ! $this->isExpiredReservation();
    }

    private function constrainToActiveSession(Builder $query, CarbonInterface $at, bool $includeUpcoming): void
    {
        $query->where('session_end_at', '>', $at);
        if (! $includeUpcoming) {
            $query->whereDate('service_date', '<=', $at->toDateString())
                ->where('session_start_at', '<=', $at);
        }
    }

    public static function sources(): array
    {
        return self::SOURCES;
    }

    public static function attendanceStatuses(): array
    {
        return self::ATTENDANCE_STATUSES;
    }

    public static function queueStatuses(): array
    {
        return self::QUEUE_STATUSES;
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'id_pasien', 'id_pasien');
    }

    public function dokter(): BelongsTo
    {
        return $this->belongsTo(Dokter::class, 'id_dokter', 'id_dokter');
    }

    public function doctorPracticeSchedule(): BelongsTo
    {
        return $this->belongsTo(DoctorPracticeSchedule::class, 'doctor_practice_schedule_id');
    }

    public function rme(): BelongsTo
    {
        return $this->belongsTo(Rme::class, 'id_rme', 'id_rme');
    }

    public function isActive(): bool
    {
        return in_array($this->queue_status, self::ACTIVE_QUEUE_STATUSES, true);
    }
}
