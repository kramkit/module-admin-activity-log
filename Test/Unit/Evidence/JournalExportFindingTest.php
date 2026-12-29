<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use PHPUnit\Framework\TestCase;

class JournalExportFindingTest extends TestCase
{
    public function testJournalExportSignalsWithoutForwardingFilterMetadata(): void
    {
        $event = [
            'event_type' => 'evidence.journal_export',
            'outcome' => 'success',
            'entity_type' => 'journal',
            'occurred_at' => '2026-12-01 10:15:00',
            'channel' => 'admin',
            'actor_name' => 'Synthetic Operator',
            'changes' => ['filter_fields' => ['after' => ['actor_name']], 'row_count' => ['after' => 12]],
        ];
        $rules = new Rules();
        self::assertSame([Rules::EXPORT, 'installation'], $rules->signal($event));
        self::assertNull($rules->signal(['outcome' => 'failure'] + $event));
        self::assertSame('Activity evidence exported', (string) Rules::label(Rules::EXPORT));

        $receipt = (new RedactedEvent())->payload($event);
        self::assertSame([
            'occurred_at_utc' => '2026-12-01 10:15:00',
            'operation' => 'evidence.journal_export',
            'outcome' => 'success',
            'channel' => 'admin',
            'parent_event_id' => null,
        ], $receipt);
        self::assertSame(['event_id' => 91] + $receipt, RedactedEvent::restore(
            91,
            json_encode($receipt, JSON_THROW_ON_ERROR),
            false
        ));
    }
}
