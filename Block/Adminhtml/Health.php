<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml;

use KramKit\AdminActivityLog\Model\Health as HealthModel;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;

class Health extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly HealthModel $health,
        private readonly AuthorizationInterface $authorization,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getSnapshot(): ?array
    {
        try {
            return $this->health->snapshot();
        } catch (\Throwable) {
            return null;
        }
    }

    public function getNavigation(): array
    {
        $pages = [
            ['view', __('Activity Log'), 'kramkit_adminactivity/event/index', []],
            ['findings', __('Activity Findings'), 'kramkit_adminactivity/finding/index', []],
            ['sessions', __('Active Admin Sessions'), 'kramkit_adminactivity/session/index', []],
            ['approve', __('Reviewed Corrections'), 'kramkit_adminactivity/correction/index', []],
            ['policy', __('Activity Policies'), 'adminhtml/system_config/edit', ['section' => 'kramkit_admin_activity']],
        ];
        $links = [];
        foreach ($pages as [$grant, $label, $route, $parameters]) {
            if ($this->authorization->isAllowed('KramKit_AdminActivityLog::' . $grant)) {
                $links[] = [$label, $this->getUrl($route, $parameters)];
            }
        }
        return $links;
    }

    public function metricLabel(string $metric): Phrase
    {
        return match ($metric) {
            'capture_error' => __('Capture error'),
            'excluded_config_path' => __('Excluded configuration field'),
            'capture_transaction_unavailable' => __('Shared write transaction unavailable'),
            'capture_async_status_unavailable' => __('Asynchronous result unavailable'),
            'adapter_skipped' => __('Other skipped adapter operation'),
            default => __('%1', $metric),
        };
    }

    public function queueAgeLabel(int $pending, ?string $at, ?int $age): Phrase
    {
        return match (true) {
            $pending === 0 => __('No pending work'),
            $age === null => __('Age unavailable'),
            default => __('%1 UTC (%2 seconds ago)', $at, $age),
        };
    }

    public function scheduledJobLabel(string $job): Phrase
    {
        return match ($job) {
            'detection' => __('Detection'),
            'forwarding' => __('Evidence Forwarding'),
            'verification' => __('Receipt Verification'),
            'email' => __('Finding Email'),
            default => __('%1', $job),
        };
    }

    public function emailStatusLabels(): array
    {
        return [
            'pending' => __('Pending'),
            'sending' => __('Handoff In Progress'),
            'handed_off' => __('Handed to Mail Transport'),
            'uncertain' => __('Handoff Uncertain'),
            'failed' => __('Preparation Failed'),
            'suppressed' => __('Suppressed'),
            'expired' => __('Expired'),
        ];
    }

    public function heartbeatStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'current' => __('Current'),
            'stalled' => __('Overdue'),
            'missing' => __('No successful run recorded'),
            'invalid' => __('Invalid completion time'),
            'disabled' => __('Disabled by policy'),
            default => __('Unavailable'),
        };
    }

    public function getCoverage(): array
    {
        return [
            [
                __('Admin sign-in and sign-out'),
                __('Credential acceptance, credential rejection and completed explicit sign-out'),
                __('Magento backend authentication events and the native sign-out action'),
                __('Acceptance can precede MFA. Provider-only results, early rejections and automatic expiry are outside this coverage.'),
            ],
            [
                __('Admin users, roles and integrations'),
                __('Stored account status, role assignments, integration status and ACL grant changes'),
                __('Admin model saves or deletes and native privilege services'),
                __('Credentials, contact information and free-text account or role data are excluded.'),
            ],
            [
                __('Products, categories and source inventory'),
                __('Stored values for supported fields and physical scopes'),
                __('Product saves, deletes and bulk attribute edits. Category model writes and source-item save or delete.'),
                __('Inventory reservations and direct stock deductions are outside source-item save coverage. An indexed price or shopper outcome requires a separate check.'),
            ],
            [
                __('Configuration'),
                __('Stored overrides for selected numeric or boolean fields'),
                __('Scoped create, update and removal through Magento configuration models'),
                __('An inherited value can exist without a stored row. Values from deployment files and excluded paths are outside this history.'),
            ],
            [
                __('Pages, blocks, orders, credit memos and sales rules'),
                __('Selected states, fields and numeric store or website assignments'),
                __('Supported entity writes and deletes'),
                __('Content, customer details, order notes, payment details and rule expressions are excluded.'),
            ],
            [
                __('Catalog imports'),
                __('Observed import, reported invalid row numbers and supported changes seen at finished batches'),
                __('Native product import with completed batch notifications'),
                __('Magento can commit a partial import across multiple writes. Concurrent external edits can affect the observed difference.'),
            ],
            [
                __('REST, GraphQL, CLI and workers'),
                __('Verified principal or worker channel, related writes and available native results'),
                __('Signed-in REST writes and GraphQL mutations, supported CLI jobs, cron cycles and queue deliveries'),
                __('General cron and queue observations confirm an attempt. A Magento bulk status is needed to report a native asynchronous result.'),
            ],
            [
                __('Direct database writes and unsupported extensions'),
                __('Unobserved'),
                __('Use the extension adapter for supported custom writes'),
                __('A missing event can also reflect a no-op, a rollback, a skipped adapter or an unavailable journal.'),
            ],
        ];
    }
}
