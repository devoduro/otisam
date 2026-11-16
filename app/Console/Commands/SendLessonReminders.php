<?php

namespace App\Console\Commands;

use App\Services\Classroom\LessonScheduler;
use Illuminate\Console\Command;

/** Reminds a class about a live lesson that starts within the next 30 minutes, once per lesson. */
class SendLessonReminders extends Command
{
    protected $signature = 'lessons:remind';

    protected $description = 'Send reminders for live lessons starting soon';

    public function handle(LessonScheduler $scheduler): int
    {
        $count = $scheduler->remindDue();
        $this->info("Reminders queued for {$count} lesson(s).");

        return self::SUCCESS;
    }
}
