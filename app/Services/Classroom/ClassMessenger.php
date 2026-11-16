<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassMessage;
use App\Models\Classroom\Classroom;
use App\Models\NotificationMessage;
use App\Models\User;
use App\Services\Audit;
use App\Services\Notifications\Notifier;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Bulk SMS and email from a teacher to their class. Messages go through the central Notifier, so
 * they are queued, logged and retried like every other message. Students who have no phone or
 * email (class-list accounts often have neither) can be reached on their parent or guardian's phone.
 */
class ClassMessenger
{
    public const CHANNELS = ['sms' => 'SMS', 'mail' => 'Email', 'both' => 'SMS and email'];

    public const AUDIENCES = ['students' => 'The students', 'guardians' => 'Their parents or guardians', 'both' => 'Students and parents or guardians'];

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * Who a message would reach: one entry per phone number or email address (a parent with two
     * children in the class gets one message), and the students nobody could reach.
     *
     * @param  Collection<int, User>  $students
     * @return array{sms: array<string, array{to: string, user_id: ?int, who: string}>, mail: array<string, array{to: string, user_id: ?int, who: string}>, unreachable: list<string>}
     */
    public function audience(Collection $students, string $channel, string $audience): array
    {
        $students->loadMissing('studentProfile');
        $sms = [];
        $mail = [];
        $unreachable = [];

        foreach ($students as $student) {
            $reached = false;
            if (in_array($channel, ['sms', 'both'], true)) {
                if (in_array($audience, ['students', 'both'], true) && Phone::isGhanaMobile($student->phone)) {
                    $number = Phone::clean($student->phone);
                    $sms[$number] ??= ['to' => $number, 'user_id' => $student->id, 'who' => $student->name];
                    $reached = true;
                }
                if (in_array($audience, ['guardians', 'both'], true) && Phone::isGhanaMobile($student->studentProfile?->guardian_phone)) {
                    $number = Phone::clean($student->studentProfile->guardian_phone);
                    $sms[$number] ??= ['to' => $number, 'user_id' => null, 'who' => 'Parent of '.$student->name];
                    $reached = true;
                }
            }
            if (in_array($channel, ['mail', 'both'], true) && in_array($audience, ['students', 'both'], true) && $student->email) {
                $mail[mb_strtolower($student->email)] ??= ['to' => $student->email, 'user_id' => $student->id, 'who' => $student->name];
                $reached = true;
            }
            if (! $reached) {
                $unreachable[] = $student->name;
            }
        }

        return compact('sms', 'mail', 'unreachable');
    }

    /** How many texts one SMS uses: 160 characters in one part (153 each when it needs several); 70 / 67 with non-Latin characters. */
    public static function smsParts(string $text): int
    {
        $length = mb_strlen($text);
        $plain = preg_match('/^[\x20-\x7E\n£¥èéùìòÇØøÅåÆæßÉÄÖÑÜ§äöñüà]*$/u', $text) === 1;
        $single = $plain ? 160 : 70;
        $multi = $plain ? 153 : 67;

        return $length === 0 ? 0 : ($length <= $single ? 1 : (int) ceil($length / $multi));
    }

    /** The text as it will be sent, signed with the teacher's name so parents know who it is from. */
    public static function signed(string $body, User $teacher, string $channel): string
    {
        $body = trim($body);

        return $channel === 'sms' ? $body.' - '.self::shortName($teacher) : $body."\n\n".$teacher->name;
    }

    /** "Mr Mensah" style: the last word of the name, with the whole name kept when it is short. */
    private static function shortName(User $teacher): string
    {
        return Str::limit(trim($teacher->name), 24, '');
    }

    /** Messages sent today by this teacher; the daily limit (config platform.messaging.daily_limit) counts them. */
    public function sentToday(User $teacher): int
    {
        return (int) ClassMessage::where('teacher_id', $teacher->id)->where('created_at', '>=', now()->startOfDay())->sum('recipients');
    }

    /**
     * Queues the messages and records the send. The caller has already checked the teacher owns the class.
     *
     * @param  Collection<int, User>  $students  the chosen students of the class
     * @return array{message: ClassMessage, queued: int, skipped: int}
     */
    public function send(Classroom $classroom, User $teacher, Collection $students, string $channel, string $audience, ?string $subject, string $body): array
    {
        $reach = $this->audience($students, $channel, $audience);
        $total = count($reach['sms']) + count($reach['mail']);

        $message = new ClassMessage(['channel' => $channel, 'audience' => $audience, 'subject' => $subject, 'body' => trim($body)]);
        $message->forceFill(['classroom_id' => $classroom->id, 'teacher_id' => $teacher->id, 'recipients' => $total, 'skipped' => count($reach['unreachable'])])->save();

        $app = config('app.name');
        foreach ($reach['sms'] as $r) {
            $this->notifier->queue(NotificationMessage::CHANNEL_SMS, $r['to'], 'class.message', 'classroom', null, self::signed($body, $teacher, 'sms'), $r['user_id'],
                "class.message.{$message->id}.sms.".md5($r['to']));
        }
        foreach ($reach['mail'] as $r) {
            $this->notifier->queue(NotificationMessage::CHANNEL_MAIL, $r['to'], 'class.message', 'classroom', $subject ?: "{$classroom->name}: message from {$teacher->name}", self::signed($body, $teacher, 'mail')."\n\n{$classroom->name} · {$app}", $r['user_id'],
                "class.message.{$message->id}.mail.".md5(mb_strtolower($r['to'])));
        }

        Audit::record('classroom', 'class.message.sent', "Message to {$classroom->name}: {$total} recipient(s) by ".self::CHANNELS[$channel], $classroom, null, ['channel' => $channel, 'audience' => $audience, 'recipients' => $total, 'skipped' => count($reach['unreachable'])]);

        return ['message' => $message, 'queued' => $total, 'skipped' => count($reach['unreachable'])];
    }

    /** Delivery so far for one bulk message: status => count. */
    public static function delivery(ClassMessage $message): Collection
    {
        return NotificationMessage::where('idempotency_key', 'like', "class.message.{$message->id}.%")
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
    }
}
