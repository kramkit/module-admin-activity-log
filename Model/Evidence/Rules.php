<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\Phrase;

class Rules
{
    public const PRIVILEGE = 'privilege_escalation';
    public const INTEGRATION = 'integration_grants';
    public const REPRICING = 'rapid_repricing';
    public const SECURITY = 'security_settings';
    public const SIGN_IN = 'sign_in_failures';
    public const EXPORT = 'sensitive_exports';

    public function signal(array $event): ?array
    {
        $eventType = $event['event_type'];
        if ($eventType === 'auth.credentials_rejected' && $event['outcome'] === 'failure') {
            return [self::SIGN_IN, 'installation'];
        }
        if (!in_array($event['outcome'], ['success', 'committed'], true)) {
            return null;
        }

        $changes = is_string($event['changes'] ?? null) ? json_decode($event['changes'], true) : ($event['changes'] ?? []);
        $changes = is_array($changes) ? $changes : [];
        $entityType = $event['entity_type'] ?? '';
        $entityId = (string) ($event['entity_id'] ?? '');
        if ($eventType === 'evidence.case_export') {
            return [self::EXPORT, 'installation'];
        }
        if ($entityType === 'config' && $this->securitySetting($entityId)) {
            return [self::SECURITY, 'installation'];
        }
        if ($entityType === 'integration' && $this->gainsResources($changes)) {
            return [self::INTEGRATION, 'installation'];
        }
        if (in_array($entityType, ['role', 'admin_role', 'admin_user'], true)
            && ($this->gainsResources($changes) || $this->gainsRole($changes))
        ) {
            return [self::PRIVILEGE, 'installation'];
        }
        if ($entityType === 'product' && (array_key_exists('price', $changes)
            || array_key_exists('special_price', $changes))
        ) {
            $actor = (int) ($event['actor_id'] ?? 0);
            if ($actor > 0) {
                return [self::REPRICING, 'admin/' . $actor];
            }
            $initiator = (string) ($event['initiator'] ?? '');
            $identified = preg_match('/^(admin|integration):([1-9][0-9]{0,9})$/D', $initiator, $matches) === 1;
            return [self::REPRICING, $identified ? $matches[1] . '/' . $matches[2] : RedactedEvent::channel($event)];
        }
        return null;
    }

    public function windowSeconds(string $code): int
    {
        return match ($code) {
            self::REPRICING => 300,
            self::SIGN_IN => 600,
            default => 0,
        };
    }

    public function threshold(string $code): int
    {
        return match ($code) {
            self::REPRICING => 10,
            self::SIGN_IN => 5,
            default => 1,
        };
    }

    public static function label(string $code): Phrase|string
    {
        return match ($code) {
            self::PRIVILEGE => __('Admin privileges expanded'),
            self::INTEGRATION => __('Integration privileges expanded'),
            self::REPRICING => __('Rapid repricing'),
            self::SECURITY => __('Security setting changed'),
            self::SIGN_IN => __('Repeated sign-in failures'),
            self::EXPORT => __('Case evidence exported'),
            default => $code,
        };
    }

    public static function explanation(string $code): Phrase
    {
        return match ($code) {
            self::PRIVILEGE => __('An Admin role or account gained a role or an allowed resource, or lost a denied resource. Review the permission changes and the initiating account.'),
            self::INTEGRATION => __('An integration gained allowed resources or lost denied resources. Review the grant against the integration’s intended permissions.'),
            self::REPRICING => __('At least 10 recorded product price changes occurred within five minutes for the same identified actor or execution channel.'),
            self::SECURITY => __('A tracked Admin, authentication, or HTTPS configuration value changed. Review the stored scope and the expected policy.'),
            self::SIGN_IN => __('At least five credential rejections occurred within ten minutes across this installation. The captured events do not identify the attempted account.'),
            self::EXPORT => __('An authorized administrator generated a CSV containing case evidence. Review the linked export event for the selected case, scope and fields.'),
            default => __('Review the supporting activity events.'),
        };
    }

    private function securitySetting(string $entityId): bool
    {
        return str_starts_with($entityId, 'admin/security/')
            || str_starts_with($entityId, 'admin/captcha/')
            || str_starts_with($entityId, 'twofactorauth/')
            || in_array($entityId, ['web/secure/use_in_adminhtml', 'web/secure/use_in_frontend'], true);
    }

    private function gainsResources(array $changes): bool
    {
        return $this->adds($changes['allowed_resources'] ?? [], 'after', 'before')
            || $this->adds($changes['denied_resources'] ?? [], 'before', 'after')
            || $this->adds($changes['resources'] ?? [], 'after', 'before');
    }

    private function gainsRole(array $changes): bool
    {
        return $this->adds($changes['role_id'] ?? [], 'after', 'before')
            || $this->adds($changes['role_ids'] ?? [], 'after', 'before')
            || $this->adds($changes['parent_id'] ?? [], 'after', 'before');
    }

    private function adds(array $change, string $newKey, string $oldKey): bool
    {
        return (bool) array_diff($this->resourceNames($change[$newKey] ?? null), $this->resourceNames($change[$oldKey] ?? null));
    }

    private function resourceNames(mixed $value): array
    {
        if (is_string($value) && str_starts_with($value, '[')) {
            $value = json_decode($value, true);
        }
        if ($value === null || $value === '') {
            return [];
        }
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $names = [];
        foreach ($values as $item) {
            if (is_string($item) || is_int($item)) {
                $name = trim((string) $item);
                if ($name !== '' && $name !== '0') {
                    $names[] = $name;
                }
            }
        }
        return $names;
    }
}
