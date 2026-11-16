<?php

namespace App\Models\Classroom;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A live lesson a teacher scheduled for a class, with its Zoom or Google Meet link. */
class LessonSession extends Model
{
    use HasUlids;

    public const PROVIDERS = ['zoom' => 'Zoom', 'meet' => 'Google Meet', 'link' => 'A meeting link I paste'];

    /** Students can see the join link this long before the start. */
    public const EARLY_MINUTES = 30;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'reminder_sent_at' => 'datetime', 'duration_minutes' => 'integer'];
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function scopeScheduled(Builder $query): Builder
    {
        return $query->where('status', 'scheduled');
    }

    public function endsAt(): CarbonInterface
    {
        return $this->starts_at->copy()->addMinutes($this->duration_minutes);
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function hasEnded(): bool
    {
        return $this->endsAt()->isPast();
    }

    /** The join link is shown to students from shortly before the start until the lesson ends. */
    public function isJoinable(): bool
    {
        return ! $this->isCancelled() && now()->between($this->starts_at->copy()->subMinutes(self::EARLY_MINUTES), $this->endsAt());
    }

    public function providerLabel(): string
    {
        return self::PROVIDERS[$this->provider] ?? $this->provider;
    }
}
