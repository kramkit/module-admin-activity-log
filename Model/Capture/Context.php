<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\User\Model\User;

class Context implements ResetAfterRequestInterface
{
    private ?string $correlation = null;
    private ?array $frame = null;
    private ?bool $consoleEntry = null;

    public function __construct(
        private readonly State $state,
        private readonly Auth $auth,
        private readonly UserContextInterface $userContext
    ) {
    }

    public function channel(): string
    {
        if ($this->frame !== null) {
            return $this->frame['channel'];
        }

        try {
            $area = $this->state->getAreaCode();
        } catch (\Magento\Framework\Exception\LocalizedException) {
            $area = Area::AREA_GLOBAL;
        }

        // Only the process entry point is stable. The area, frame and authenticated actor can change.
        $this->consoleEntry ??= PHP_SAPI === 'cli' && defined('BP')
            && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(BP . '/bin/magento')
            && is_file(BP . '/bin/magento');
        if ($this->consoleEntry) {
            return 'cli';
        }

        return match ($area) {
            Area::AREA_ADMINHTML => 'admin',
            Area::AREA_WEBAPI_REST => 'rest',
            Area::AREA_GRAPHQL => 'graphql',
            Area::AREA_CRONTAB => 'cron',
            default => 'unattributed',
        };
    }

    public function canCapture(): bool
    {
        $channel = $this->channel();
        return match ($channel) {
            'admin' => $this->actorId() !== null,
            'rest', 'graphql' => $this->initiator() !== null,
            'cron', 'queue' => true,
            'cli' => $this->isLiveCli(),
            default => false,
        };
    }

    private function isLiveCli(): bool
    {
        foreach (array_slice($_SERVER['argv'] ?? [], 1) as $argument) {
            if (str_starts_with($argument, 'setup:')) {
                return false;
            }
        }
        return defined('BP') && is_file(BP . '/app/etc/env.php');
    }

    /** Read the current Admin once at the start of a model change. Never retain identity across writes. */
    public function captureActor(): ?array
    {
        if ($this->channel() === 'admin' && $this->frame === null) {
            $identity = $this->identity();
            return $identity[0] === null ? null : $identity;
        }
        return $this->canCapture() ? [$this->actorId(), $this->actorName()] : null;
    }

    public function actorId(): ?int
    {
        if ($this->frame !== null) {
            return $this->frame['actorId'];
        }

        return $this->identity()[0];
    }

    public function actorName(): ?string
    {
        if ($this->frame !== null) {
            return $this->frame['actorName'];
        }

        return $this->identity()[1];
    }

    public function executor(): string
    {
        return $this->channel();
    }

    public function initiator(): ?string
    {
        if ($this->frame !== null) {
            return $this->frame['initiator'];
        }

        if ($this->channel() === 'admin') {
            $actorId = $this->actorId();
            return $actorId === null ? null : 'admin:' . $actorId;
        }

        if (in_array($this->channel(), ['rest', 'graphql'], true)) {
            [$type, $id] = $this->tokenPrincipal();
            if ($id > 0 && $type === UserContextInterface::USER_TYPE_INTEGRATION) {
                return 'integration:' . $id;
            }
            if ($id > 0 && $type === UserContextInterface::USER_TYPE_ADMIN) {
                return 'admin:' . $id;
            }
            if ($id > 0 && $type === UserContextInterface::USER_TYPE_CUSTOMER) {
                return 'customer';
            }
        }

        return null;
    }

    private function identity(): array
    {
        if ($this->channel() === 'admin') {
            try {
                $user = $this->auth->getUser();
                if ($user instanceof User && (int) $user->getId() > 0) {
                    return [(int) $user->getId(), (string) $user->getUserName()];
                }
            } catch (\Throwable) {
                return [null, null];
            }
        }
        if (in_array($this->channel(), ['rest', 'graphql'], true)) {
            [$type, $id] = $this->tokenPrincipal();
            if ($type === UserContextInterface::USER_TYPE_ADMIN && $id > 0) {
                return [$id, null];
            }
        }

        return [null, null];
    }

    private function tokenPrincipal(): array
    {
        try {
            return [$this->userContext->getUserType(), (int) $this->userContext->getUserId()];
        } catch (\Throwable) {
            // Magento owns authorization. A failed observation grants no identity.
            return [null, 0];
        }
    }

    public function correlationId(): string
    {
        return $this->frame['correlationId'] ?? ($this->correlation ??= bin2hex(random_bytes(16)));
    }

    public function parentEventId(): ?int
    {
        return $this->frame['parentEventId'] ?? null;
    }

    /** @internal Wrap work initiated by a verified native channel or previously recorded parent. */
    public function run(
        callable $operation,
        string $channel,
        string $correlationId,
        ?int $parentEventId,
        ?string $initiator,
        ?int $actorId = null,
        ?string $actorName = null
    ): mixed {
        $previous = $this->frame;
        $this->frame = compact('channel', 'correlationId', 'parentEventId', 'initiator', 'actorId', 'actorName');
        try {
            return $operation();
        } finally {
            $this->frame = $previous;
        }
    }

    public function _resetState(): void
    {
        $this->consoleEntry = null;
        $this->correlation = null;
        $this->frame = null;
    }
}
