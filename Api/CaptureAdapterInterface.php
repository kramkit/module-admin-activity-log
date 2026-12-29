<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Api;

/**
 * Declares the safe fields a server-side extension may supply to the journal.
 *
 * Field names and classifications must be fixed in source. Values must never contain customer identifiers,
 * credentials, tokens, free text, or user-controlled identifiers even when encoded as numbers.
 *
 * @api
 */
interface CaptureAdapterInterface
{
    /** A stable, namespaced entity type starting with ext_. */
    public function entityType(): string;

    /** @return array<string, 'boolean'|'integer'|'decimal'> Map of safe field names to value classifications. */
    public function fields(): array;
}
