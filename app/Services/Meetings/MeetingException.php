<?php

namespace App\Services\Meetings;

use RuntimeException;

/** A meeting provider refused the request or could not be reached. The message is safe to show a teacher. */
class MeetingException extends RuntimeException {}
