<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Revision
{
    public const PATH = Targets::FLAT_RATE;
    public const THRESHOLD = Targets::FREE_SHIPPING;
    private string $path = self::PATH;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function supports(?string $path): bool
    {
        return Targets::permission($path) !== null;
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
        $select = $db->select()->from($this->table(), 'revision')
            ->where('scope = ?', $scope)->where('scope_id = ?', $id);
        if ($this->usesSharedTable()) {
            $select->where('path = ?', $this->path);
        }
        $select->forUpdate($lock);
        $row = $db->fetchOne($select);
        if ($row === false && $lock && $scope === 'default') {
            // Lock the default counter even before its first write when gap locks are unavailable.
            $db->insertOnDuplicate($this->table(), $this->revisionRow($scope, $id, 0), ['scope_id']);
            $row = $db->fetchOne($select);
        }

        return $row === false ? 0 : (int) $row;
    }

    public function synchronized(callable $operation): mixed
    {
        $db = $this->resource->getConnection();
        // Preserve the shared lock used by existing installations and plans.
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
            $this->revisionRow($name, 0, $revision),
            ['revision']
        );
    }

    private function revisionRow(string $scope, int $id, int $revision): array
    {
        $row = ['scope' => $scope, 'scope_id' => $id, 'revision' => $revision];
        if ($this->usesSharedTable()) {
            $row['path'] = $this->path;
        }
        return $row;
    }

    private function table(): string
    {
        return $this->resource->getTableName(match ($this->path) {
            self::PATH => 'kramkit_admin_activity_config_revision',
            self::THRESHOLD => 'kramkit_admin_activity_threshold_revision',
            default => 'kramkit_admin_activity_setting_revision',
        });
    }

    private function usesSharedTable(): bool
    {
        return $this->path !== self::PATH && $this->path !== self::THRESHOLD;
    }

    private function namePrefix(): string
    {
        $target = $this->resource->getTableName('core_config_data');
        if ($this->path !== self::PATH) {
            $target .= '_' . $this->path;
        }
        return 'kk_activity_' . substr(hash('sha256', $target), 0, 20);
    }

    private function definitions(): array
    {
        $table = $this->resource->getConnection()->quoteIdentifier($this->table());
        $path = $this->path;
        $columns = 'scope, scope_id, revision';
        $pathColumn = '';
        $binary = '';
        if ($this->usesSharedTable()) {
            $columns = 'path, ' . $columns;
            $pathColumn = "'$path', ";
            $binary = 'BINARY ';
        }
        $changedScope = static function (string $row) use ($path, $pathColumn, $binary): string {
            return "SELECT $pathColumn$row.scope, $row.scope_id, 1 FROM DUAL"
                . " WHERE $binary$row.path = '$path' AND $row.scope IN ('default','websites','stores')";
        };
        $prefix = $this->namePrefix();
        $insert = "INSERT INTO $table ($columns) ";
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
