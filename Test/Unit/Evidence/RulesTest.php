<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Rules;
use PHPUnit\Framework\TestCase;

class RulesTest extends TestCase
{
    public function testDetectsTheSixRuleFamilies(): void
    {
        $rules = new Rules();
        $this->assertSame([Rules::PRIVILEGE, 'installation'], $rules->signal([
            'event_type' => 'role.grants_updated',
            'outcome' => 'success',
            'entity_type' => 'role',
            'changes' => '{"allowed_resources":{"before":"Magento_Backend::stores","after":"Magento_Backend::stores, Magento_Catalog::products"}}',
        ]));
        $this->assertSame([Rules::INTEGRATION, 'installation'], $rules->signal([
            'event_type' => 'integration.grants_updated',
            'outcome' => 'success',
            'entity_type' => 'integration',
            'changes' => ['allowed_resources' => ['before' => '', 'after' => 'Magento_Catalog::products']],
        ]));
        $this->assertSame([Rules::REPRICING, 'integration/48'], $rules->signal([
            'event_type' => 'product.updated',
            'outcome' => 'success',
            'entity_type' => 'product',
            'channel' => 'rest',
            'initiator' => 'integration:48',
            'changes' => ['price' => ['before' => '101.00', 'after' => '109.00']],
        ]));
        $this->assertSame([Rules::SECURITY, 'installation'], $rules->signal([
            'event_type' => 'config.deleted',
            'outcome' => 'success',
            'entity_type' => 'config',
            'entity_id' => 'admin/security/lockout_threshold',
        ]));
        $this->assertSame([Rules::SIGN_IN, 'installation'], $rules->signal([
            'event_type' => 'auth.credentials_rejected',
            'outcome' => 'failure',
        ]));
        $this->assertSame([Rules::EXPORT, 'installation'], $rules->signal([
            'event_type' => 'evidence.case_export',
            'outcome' => 'success',
        ]));
    }

    public function testPriceSignalUsesTheStoredActorBeforeOtherPrincipals(): void
    {
        $rules = new Rules();
        $event = [
            'event_type' => 'product.updated', 'outcome' => 'success', 'entity_type' => 'product',
            'channel' => 'queue', 'changes' => ['special_price' => ['before' => '4.00', 'after' => null]],
        ];
        self::assertSame([Rules::REPRICING, 'admin/8'], $rules->signal($event + [
            'actor_id' => 8, 'initiator' => 'integration:58',
        ]));
        self::assertSame([Rules::REPRICING, 'queue'], $rules->signal($event));
        $event['changes'] = ['status' => 0];
        self::assertNull($rules->signal($event));
    }

    public function testExcludesFailedWritesAndRevokedOrReorderedGrants(): void
    {
        $rules = new Rules();
        $event = ['event_type' => 'role.grants_updated', 'outcome' => 'success', 'entity_type' => 'role'];
        $this->assertNull($rules->signal($event + [
            'changes' => ['allowed_resources' => ['before' => 'a, b, c', 'after' => 'c, a']],
        ]));
        $this->assertNull($rules->signal($event + [
            'changes' => ['role_ids' => ['before' => '1, 2', 'after' => '2, 1']],
        ]));
        $this->assertNull($rules->signal(['event_type' => 'evidence.case_export', 'outcome' => 'failure']));
        $this->assertSame(10, $rules->threshold(Rules::REPRICING));
        $this->assertSame(300, $rules->windowSeconds(Rules::REPRICING));
        $this->assertSame(5, $rules->threshold(Rules::SIGN_IN));
        $this->assertSame(600, $rules->windowSeconds(Rules::SIGN_IN));
    }
}
