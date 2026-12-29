<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Intake;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use PHPUnit\Framework\TestCase;

class RedactedEventTest extends TestCase
{
    public function testFixedExternalPayloadOmitsPrivateIdentityAndCustomValues(): void
    {
        $row = [
            'event_type' => 'product.private-canary',
            'occurred_at' => '2026-12-29 10:00:00',
            'outcome' => 'success',
            'actor_id' => 196,
            'actor_name' => 'Private Admin',
            'entity_id' => 'private config path',
            'product_sku' => 'private sku',
            'correlation_id' => 'private correlation',
            'changes' => '{"value":{"after":"private value"}}',
            'channel' => 'rest',
            'initiator' => 'integration:28',
            'network_address' => '192.0.2.31',
            'parent_event_id' => 17,
        ];
        $redaction = new RedactedEvent();
        $expected = [
            'event_id' => 62,
            'occurred_at_utc' => '2026-12-29 10:00:00',
            'operation' => 'activity.event',
            'outcome' => 'success',
            'channel' => 'rest',
            'parent_event_id' => 17,
        ];
        self::assertSame($expected, $redaction->project(62, $row));
        $policy = $this->createStub(Policy::class);
        $policy->method('forward')->willReturn(true);
        $fields = (new Intake($policy, $this->createStub(Rules::class), $redaction))->forwarding($row);
        self::assertSame([
            'forwarding_pending' => 1,
            'pending_evidence' => json_encode(array_slice($expected, 1), JSON_THROW_ON_ERROR),
        ], $fields);
        self::assertSame($expected, RedactedEvent::restore(62, $fields['pending_evidence'], false));
        self::assertSame($expected, RedactedEvent::restore(62, json_encode($expected, JSON_THROW_ON_ERROR), true));
    }

    public function testForwardingDisabledLeavesTheJournalInsertUnchanged(): void
    {
        $policy = $this->createStub(Policy::class);
        $policy->method('forward')->willReturn(false);
        $intake = new Intake($policy, $this->createStub(Rules::class), new RedactedEvent());
        self::assertSame([], $intake->forwarding([]));
    }
}
