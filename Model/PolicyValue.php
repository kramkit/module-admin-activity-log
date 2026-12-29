<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class PolicyValue extends Value
{
    public const FIELDS = [
        'kramkit_admin_activity/evidence/detection_enabled',
        'kramkit_admin_activity/evidence/recipient_ids',
        'kramkit_admin_activity/evidence/alert_limit',
        'kramkit_admin_activity/evidence/finding_days',
        'kramkit_admin_activity/evidence/forward_enabled',
        'kramkit_admin_activity/evidence/email_enabled',
        'kramkit_admin_activity/evidence/email_recipient_ids',
        'kramkit_admin_activity/network/enabled',
        'kramkit_admin_activity/network/days',
        'kramkit_admin_activity/retention/enabled',
        'kramkit_admin_activity/retention/auth_days',
        'kramkit_admin_activity/retention/catalog_days',
        'kramkit_admin_activity/retention/config_days',
        'kramkit_admin_activity/retention/business_days',
        'kramkit_admin_activity/retention/governance_days',
        'kramkit_admin_activity/retention/legacy_days',
    ];

    public function beforeSave()
    {
        $path = (string) $this->getPath();
        if (!is_scalar($this->getValue()) || !self::valid($path, (string) $this->getValue())) {
            throw new LocalizedException(__('Check the allowed range or recipient list for %1.', $path));
        }
        return parent::beforeSave();
    }

    public static function valid(string $path, string $value): bool
    {
        if (!in_array($path, self::FIELDS, true)) {
            return false;
        }
        if (str_ends_with($path, 'recipient_ids')) {
            if ($value === '') {
                return true;
            }
            $ids = explode(',', $value);
            if (count($ids) > 32 || strlen($value) > 512) {
                return false;
            }
            foreach ($ids as $id) {
                if (!preg_match('/^[1-9][0-9]{0,9}$/D', trim($id)) || (int) $id > 4294967295) {
                    return false;
                }
            }
            return true;
        }
        if (str_ends_with($path, 'enabled')) {
            return in_array($value, ['0', '1'], true);
        }
        $max = match ($path) {
            'kramkit_admin_activity/evidence/alert_limit' => 100,
            'kramkit_admin_activity/network/days' => 365,
            default => 3650,
        };
        return preg_match('/^[1-9][0-9]{0,3}$/D', $value) && (int) $value <= $max;
    }
}
