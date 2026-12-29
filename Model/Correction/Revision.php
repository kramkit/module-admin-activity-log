<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Revision
{
    public const PATH = 'carriers/flatrate/price';
    public const THRESHOLD = 'carriers/freeshipping/free_shipping_subtotal';
    private string $path = self::PATH;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function supports(?string $path): bool
    {
        return $path === self::PATH || $path === self::THRESHOLD;
    }

    /** Each allowed path has independent counters and trigger definitions. */
    public function forPath(string $path): self
    {
        if (!self::supports($path)) {
            throw new LocalizedException(__('This configuration path is outside the reviewed correction workflow.'));
        }
        if ($this->path === $path) {
            return $this;
        }
        $guard = clone $this;
        $guard->path = $path;
        return $guard;
    }

    public function capture(string $scope): ?array
    {
        if (!preg_match('~^(default|websites|stores)/(\d+)$~D', $scope, $parts)) {
            return null;
        }

        try {
            if ($this->contractStatus() !== 'installed') {
                return null;
            }

            return [
                'epoch' => $this->value('epoch', 0),
                'revision' => $this->value($parts[1], (int) $parts[2]),
            ];
        } catch (\Throwable) {
            // Changes may still be observed during installation, but are ineligible for correction.
            return null;
        }
    }

    public function requireEpoch(): int
    {
        if ($this->contractStatus() !== 'installed') {
            throw new LocalizedException(__('The database correction guard is unavailable.'));
        }

        return $this->value('epoch', 0);
    }

    public function value(string $scope, int $id, bool $lock = false): int
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchOne(
            $db->select()->from($this->table(), 'revision')
                ->where('scope = ?', $scope)->where('scope_id = ?', $id)->forUpdate($lock)
        );

        return $row === false ? 0 : (int) $row;
    }

    public function synchronized(callable $operation): mixed
    {
        $db = $this->resource->getConnection();
        // Serialize guard installation and plan changes across both paths, including RC2 plans.
        $lock = $this->forPath(self::PATH)->namePrefix() . '_lck';
        if ((int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw new LocalizedException(__('The correction guard is busy. Try again soon.'));
        }

        try {
            return $operation();
        } finally {
            $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function contractStatus(): string
    {
        $managed = $this->existingDefinitions();
        $expected = $this->definitions();
        if (!$managed) {
            return 'missing';
        }
        foreach ($managed as $name => $definition) {
            if ($definition !== $expected[$name]) {
                return 'conflict';
            }
        }
        $epoch = $this->value('epoch', 0);

        return count($managed) === count($expected) && $epoch > 0 && $this->value('ready', 0) === $epoch
            ? 'installed'
            : 'incomplete';
    }

    public function changeInstallation(bool $install): string
    {
        return $this->synchronized(function () use ($install): string {
            $status = $this->contractStatus();
            if ($status === 'conflict') {
                throw new LocalizedException(__('A trigger with a managed name has a different definition.'));
            }
            if (($install && $status === 'installed') || (!$install && $status === 'missing')) {
                return $status;
            }

            $db = $this->resource->getConnection();
            $this->writeMarker('epoch', $this->value('epoch', 0) + 1);
            $this->writeMarker('ready', 0);

            $existing = $this->existingDefinitions();
            foreach ($this->definitions() as $name => [$event, $body]) {
                $identifier = $db->quoteIdentifier($name);
                if ($install && !isset($existing[$name])) {
                    $target = $db->quoteIdentifier($this->resource->getTableName('core_config_data'));
                    $db->query("CREATE TRIGGER $identifier AFTER $event ON $target FOR EACH ROW $body");
                } elseif (!$install && isset($existing[$name])) {
                    $db->query("DROP TRIGGER $identifier");
                }
            }

            if ($install) {
                $this->writeMarker('ready', $this->value('epoch', 0));
            }

            return $this->contractStatus();
        });
    }

    private function writeMarker(string $name, int $revision): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->table(),
            ['scope' => $name, 'scope_id' => 0, 'revision' => $revision],
            ['revision']
        );
    }

    private function table(): string
    {
        return $this->resource->getTableName($this->path === self::THRESHOLD
            ? 'kramkit_admin_activity_threshold_revision' : 'kramkit_admin_activity_config_revision');
    }

    private function namePrefix(): string
    {
        $target = $this->resource->getTableName('core_config_data');
        if ($this->path === self::THRESHOLD) {
            $target .= '_' . self::THRESHOLD;
        }
        return 'kk_activity_' . substr(hash('sha256', $target), 0, 20);
    }

    private function definitions(): array
    {
        $table = $this->resource->getConnection()->quoteIdentifier($this->table());
        $path = $this->path;
        $changedScope = static function (string $row) use ($path): string {
            return "SELECT $row.scope, $row.scope_id, 1 FROM DUAL"
                . " WHERE $row.path = '$path' AND $row.scope IN ('default','websites','stores')";
        };
        $prefix = $this->namePrefix();
        $insert = "INSERT INTO $table (scope, scope_id, revision) ";
        $increment = ' ON DUPLICATE KEY UPDATE revision = revision + 1';

        return [
            $prefix . '_ins' => ['INSERT', $insert . $changedScope('NEW') . $increment],
            $prefix . '_upd' => [
                'UPDATE',
                $insert . $changedScope('OLD') . ' UNION ' . $changedScope('NEW') . $increment,
            ],
            $prefix . '_del' => ['DELETE', $insert . $changedScope('OLD') . $increment],
        ];
    }

    private function existingDefinitions(): array
    {
        $db = $this->resource->getConnection();
        $names = $db->quoteInto('TRIGGER_NAME IN (?)', array_keys($this->definitions()));
        $rows = $db->fetchAll(
            'SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, EVENT_OBJECT_TABLE, ACTION_STATEMENT'
            . ' FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND ' . $names
        );
        $expected = $this->definitions();
        $definitions = [];
        foreach ($rows as $row) {
            $name = $row['TRIGGER_NAME'];
            $matches = $row['ACTION_TIMING'] === 'AFTER'
                && $row['EVENT_OBJECT_TABLE'] === $this->resource->getTableName('core_config_data')
                && $row['EVENT_MANIPULATION'] === $expected[$name][0]
                && $this->normalize($row['ACTION_STATEMENT']) === $this->normalize($expected[$name][1]);

            $definitions[$name] = $matches ? $expected[$name] : [];
        }

        return $definitions;
    }

    private function normalize(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
