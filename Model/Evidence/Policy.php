<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;

class Policy
{
    private const XML_PATH = 'kramkit_admin_activity/evidence/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly DeploymentConfig $deployment
    ) {
    }

    public function detect(): bool
    {
        return $this->config->isSetFlag(self::XML_PATH . 'detection_enabled');
    }

    public function forward(): bool
    {
        return $this->config->isSetFlag(self::XML_PATH . 'forward_enabled');
    }

    public function forwardDirectory(): string
    {
        $directory = $this->deployment->get('kramkit/activity/forward_directory');
        return is_string($directory) ? $directory : '';
    }

    public function recipientIds(): array
    {
        return $this->configuredRecipients('recipient_ids');
    }

    public function emailEnabled(): bool
    {
        return $this->config->isSetFlag(self::XML_PATH . 'email_enabled');
    }

    public function emailRecipientIds(): array
    {
        return $this->configuredRecipients('email_recipient_ids');
    }

    private function configuredRecipients(string $field): array
    {
        $recipients = [];
        foreach (explode(',', (string) $this->config->getValue(self::XML_PATH . $field)) as $value) {
            $id = filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
            if ($id !== false) {
                $recipients[$id] = $id;
            }
            if (count($recipients) === 32) {
                break;
            }
        }
        return array_values($recipients);
    }

    public function alertLimit(): int
    {
        $value = $this->config->getValue(self::XML_PATH . 'alert_limit');
        return $value === null ? 10 : max(1, min(100, (int) $value));
    }

    public function findingDays(): int
    {
        $value = $this->config->getValue(self::XML_PATH . 'finding_days');
        return $value === null ? 180 : max(1, min(3650, (int) $value));
    }
}
