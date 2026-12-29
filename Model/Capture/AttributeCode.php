<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

/** Temporary input to the native repository. The repository returns the actual EAV attributes. */
class AttributeCode
{
    public function __construct(private readonly string $code)
    {
    }

    public function getAttributeCode(): string
    {
        return $this->code;
    }
}
