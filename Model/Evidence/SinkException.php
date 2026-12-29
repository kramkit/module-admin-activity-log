<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

class SinkException extends \RuntimeException
{
    public const UNAVAILABLE = 'sink_unavailable';
    public const WRONG_SINK = 'wrong_sink';
    public const INTEGRITY_ERROR = 'integrity_error';
}
