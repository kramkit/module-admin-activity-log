<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use Magento\Framework\MessageQueue\CallbackInvoker;
use Magento\Framework\MessageQueue\EnvelopeInterface;
use Magento\Framework\MessageQueue\QueueInterface;

class CaptureQueueDelivery
{
    public function __construct(
        private readonly Context $context,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundInvoke(
        CallbackInvoker $subject,
        callable $proceed,
        QueueInterface $queue,
        $maxNumberOfMessages,
        $callback,
        $maxIdleTime = null,
        $sleep = null
    ): mixed {
        return $proceed($queue, $maxNumberOfMessages, $this->wrap($callback), $maxIdleTime, $sleep);
    }

    public function aroundSubscribe(QueueInterface $subject, callable $proceed, $callback): mixed
    {
        return $proceed($this->wrap($callback));
    }

    private function wrap(mixed $callback): mixed
    {
        if (!is_callable($callback)) {
            return $callback;
        }

        return function (...$arguments) use ($callback) {
            $operation = static fn () => $callback(...$arguments);
            $message = $arguments[0] ?? null;
            if (!$message instanceof EnvelopeInterface || $this->context->channel() === 'queue') {
                return $operation();
            }

            $topic = $message->getProperties()['topic_name'] ?? '';
            if (is_string($topic) && (str_starts_with($topic, 'async.') || str_starts_with($topic, 'product_action_attribute.'))) {
                return $operation();
            }
            return $this->context->run(
                fn () => $this->operations->run('queue_delivery', $operation, recordTerminal: false),
                'queue',
                bin2hex(random_bytes(16)),
                null,
                null
            );
        };
    }
}
