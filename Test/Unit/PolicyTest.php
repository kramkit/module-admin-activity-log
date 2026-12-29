<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Model\Network;
use KramKit\AdminActivityLog\Model\PolicyValue;
use KramKit\AdminActivityLog\Model\Retention;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    public function testUntrustedTrafficCannotSelectItsOwnNetworkAddress(): void
    {
        $network = new Network(
            $this->createStub(RequestInterface::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(DeploymentConfig::class),
            $this->createStub(Session::class)
        );
        $trusted = ['192.0.2.40', '2001:db8::2'];
        self::assertSame('192.0.2.8', $network->resolve('192.0.2.8', '203.0.113.45', $trusted));
        self::assertSame('192.0.2.8', $network->resolve('192.0.2.40', '203.0.113.45, 192.0.2.8, 2001:db8::2', $trusted));
        self::assertNull($network->resolve('192.0.2.40', '192.0.2.8, malformed', $trusted));
        self::assertNull($network->resolve('192.0.2.40', '2001:db8::2', $trusted));
        self::assertNull($network->resolve('192.0.2.40', str_repeat(' ', 1025), $trusted));
        self::assertNull($network->resolve('bad-peer', '192.0.2.8', $trusted));
    }

    public function testInvalidPolicyCannotEnableDeletionOrSelectUnboundedRecipients(): void
    {
        $root = 'kramkit_admin_activity/';
        self::assertFalse(PolicyValue::valid($root . 'retention/enabled', 'yes'));
        self::assertFalse(PolicyValue::valid($root . 'retention/catalog_days', '0'));
        self::assertFalse(PolicyValue::valid($root . 'retention/auth_days', '999999'));
        self::assertFalse(PolicyValue::valid($root . 'retention/legacy_days', '-1'));
        self::assertTrue(PolicyValue::valid($root . 'network/days', '365'));
        self::assertFalse(PolicyValue::valid($root . 'network/days', '366'));
        self::assertFalse(PolicyValue::valid($root . 'other/days', '1'));
        $ids = $root . 'evidence/recipient_ids';
        self::assertTrue(PolicyValue::valid($ids, ''));
        self::assertTrue(PolicyValue::valid($ids, '1, 4, 21'));
        self::assertFalse(PolicyValue::valid($ids, '1, 0'));
        self::assertFalse(PolicyValue::valid($ids, '1, example'));
        self::assertFalse(PolicyValue::valid($ids, implode(',', range(1, 33))));
        self::assertTrue(PolicyValue::valid($root . 'evidence/email_enabled', '0'));
        self::assertFalse(PolicyValue::valid($root . 'evidence/email_enabled', 'yes'));
        $emailIds = $root . 'evidence/email_recipient_ids';
        self::assertTrue(PolicyValue::valid($emailIds, '1, 4, 21'));
        self::assertFalse(PolicyValue::valid($emailIds, 'recipient@example.test'));
        self::assertFalse(PolicyValue::valid($emailIds, implode(',', range(1, 33))));
    }

    public function testRetentionGroupsSeparateActorAndBusinessRecords(): void
    {
        self::assertSame('auth', Retention::group('auth.logout'));
        self::assertSame('catalog', Retention::group('source_item.deleted'));
        self::assertSame('governance', Retention::group('policy.hold'));
        self::assertSame('governance', Retention::group('integration.grants_updated'));
        self::assertSame('business', Retention::group('order.updated'));
        self::assertSame('config', Retention::group('config.updated'));
    }
}
