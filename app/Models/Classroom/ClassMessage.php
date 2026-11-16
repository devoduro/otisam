<?php

namespace App\Models\Classroom;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One bulk SMS / email a teacher sent to a class. Written by ClassMessenger, never mass-assigned from input. */
class ClassMessage extends Model
{
    protected $fillable = ['channel', 'audience', 'subject', 'body'];

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }
}
