<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;

class ContextTest extends TestCase
{
    public function testAdminSnapshotReadsOneIdentityAndDoesNotSurviveSignOut(): void
    {
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn(Area::AREA_ADMINHTML);
        $user = $this->createStub(\Magento\User\Model\User::class);
        $user->method('getId')->willReturn(42);
        $user->method('getUserName')->willReturn('Reviewer');
        $auth = $this->createMock(Auth::class);
        $auth->expects(self::exactly(2))->method('getUser')->willReturnOnConsecutiveCalls($user, null);
        $context = new Context($state, $auth, $this->createStub(UserContextInterface::class));
        self::assertSame([42, 'Reviewer'], $context->captureActor());
        self::assertNull($context->captureActor());
    }

    public function testRestIntegrationIsNotAnAdminActor(): void
    {
        $context = $this->context(Area::AREA_WEBAPI_REST, UserContextInterface::USER_TYPE_INTEGRATION, 12);

        self::assertTrue($context->canCapture());
        self::assertSame([null, null], $context->captureActor());
        self::assertSame('rest', $context->channel());
        self::assertSame('integration:12', $context->initiator());
        self::assertNull($context->actorId());
        self::assertNull($context->actorName());
    }

    public function testGraphQlCustomerIsRecordedWithoutCustomerId(): void
    {
        $context = $this->context(Area::AREA_GRAPHQL, UserContextInterface::USER_TYPE_CUSTOMER, 35);

        self::assertTrue($context->canCapture());
        self::assertSame('customer', $context->initiator());
        self::assertNull($context->actorId());
    }

    public function testGuestIsOutsideCapture(): void
    {
        $context = $this->context(Area::AREA_GRAPHQL, UserContextInterface::USER_TYPE_GUEST, null);

        self::assertFalse($context->canCapture());
        self::assertNull($context->captureActor());
        self::assertNull($context->initiator());
    }

    public function testNestedFailedOperationRestoresOuterRequest(): void
    {
        $context = $this->context(Area::AREA_WEBAPI_REST, UserContextInterface::USER_TYPE_ADMIN, 73);
        $requestCorrelation = $context->correlationId();
        $workerCorrelation = str_repeat('0', 32);
        $error = new \RuntimeException('fixture');

        try {
            $context->run(
                static function () use ($context, $workerCorrelation, $error): never {
                    self::assertSame($workerCorrelation, $context->correlationId());
                    self::assertSame('queue', $context->executor());
                    self::assertSame('admin:73', $context->initiator());
                    self::assertSame(152, $context->parentEventId());
                    self::assertNull($context->actorId());
                    throw $error;
                },
                'queue',
                $workerCorrelation,
                152,
                'admin:73'
            );
            self::fail('The original operation exception did not propagate.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertSame($requestCorrelation, $context->correlationId());
        self::assertSame(73, $context->actorId());
        self::assertNull($context->parentEventId());
        $context->_resetState();
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $context->correlationId());
        self::assertNotSame($requestCorrelation, $context->correlationId());
    }

    private function context(string $area, int $type, ?int $id): Context
    {
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn($area);
        $identity = $this->createStub(UserContextInterface::class);
        $identity->method('getUserType')->willReturn($type);
        $identity->method('getUserId')->willReturn($id);
        return new Context($state, $this->createStub(Auth::class), $identity);
    }
}
