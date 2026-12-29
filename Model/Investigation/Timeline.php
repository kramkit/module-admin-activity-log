<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Select;

class Timeline
{
    public const REQUEST = 'request';
    public const RECORD = 'record';
    public const NEWER = 'newer';
    public const OLDER = 'older';

    private const PAGE_SIZE = 25;
    private const PERSONAL_PERMISSION = 'KramKit_AdminActivityLog::personal';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function findSource(int $eventId): array|false
    {
        return $this->resource->getConnection()->fetchRow($this->select([
            'event_id', 'correlation_id', 'entity_type', 'entity_id', 'scope',
        ])->where('event_id = ?', $eventId)->limit(1));
    }

    public static function hasRequest(array $source): bool
    {
        return ($source['correlation_id'] ?? '') !== '';
    }

    public static function hasRecord(array $source): bool
    {
        return ($source['entity_type'] ?? '') !== ''
            && ($source['entity_id'] ?? '') !== ''
            && ($source['scope'] ?? '') !== '';
    }

    public function page(
        array $source,
        string $mode,
        ?int $cursor,
        ?string $direction,
        ?TimelineFilters $filters = null
    ): array {
        $canViewPersonal = $this->authorization->isAllowed(self::PERSONAL_PERMISSION);
        $columns = [
            'event_id', 'occurred_at', 'event_type', 'outcome', 'entity_type', 'entity_id', 'scope',
            'channel', 'parent_event_id', 'changed_fields', 'actor_id',
        ];
        $field = $filters?->values()['changed_field'] ?? null;
        if ($field !== null) {
            $columns[] = 'changes';
        }
        if ($canViewPersonal) {
            $columns = [...$columns, 'actor_name', 'initiator'];
        }
        $query = $this->select($columns);
        if ($mode === self::RECORD && self::hasRecord($source)) {
            $query->where('entity_type = ?', $source['entity_type'])
                ->where('entity_id = ?', $source['entity_id'])
                ->where('scope = ?', $source['scope'])
                ->where('CAST(entity_type AS BINARY) = CAST(? AS BINARY)', $source['entity_type'])
                ->where('CAST(entity_id AS BINARY) = CAST(? AS BINARY)', $source['entity_id'])
                ->where('CAST(scope AS BINARY) = CAST(? AS BINARY)', $source['scope']);
        } elseif ($mode === self::REQUEST && self::hasRequest($source)) {
            $query->where('correlation_id = ?', $source['correlation_id']);
        } else {
            throw new \InvalidArgumentException('The source does not support this timeline.');
        }
        $filters?->apply($query);

        [$rows, $hasNewer, $hasOlder] = $cursor === null
            ? $this->aroundSource($query, (int) $source['event_id'])
            : $this->fromCursor($query, $cursor, $direction === self::NEWER);

        if ($field !== null) {
            foreach ($rows as $index => $row) {
                $change = RecordedChange::decode($row['changes'])[$field] ?? null;
                unset($rows[$index]['changes']);
                foreach (['before', 'after'] as $side) {
                    $rows[$index][$side] = $change === null ? null
                        : RecordedChange::format($change[$side], $change[$side . '_exists']);
                }
            }
        }

        return [
            'rows' => $rows,
            'canViewPersonal' => $canViewPersonal,
            'newer' => $rows && $hasNewer ? (int) $rows[0]['event_id'] : null,
            'older' => $rows && $hasOlder ? (int) $rows[array_key_last($rows)]['event_id'] : null,
        ];
    }

    private function aroundSource(Select $query, int $source): array
    {
        $newerLimit = intdiv(self::PAGE_SIZE, 2);
        $newer = $this->read($query, '>', $source, true, $newerLimit + 1);
        $hasNewer = count($newer) > $newerLimit;
        $newer = array_slice($newer, 0, $newerLimit);

        $olderLimit = self::PAGE_SIZE - count($newer);
        $older = $this->read($query, '<=', $source, false, $olderLimit + 1);

        return [
            [...array_reverse($newer), ...array_slice($older, 0, $olderLimit)],
            $hasNewer,
            count($older) > $olderLimit,
        ];
    }

    private function fromCursor(Select $query, int $cursor, bool $newer): array
    {
        $rows = $this->read($query, $newer ? '>' : '<', $cursor, $newer, self::PAGE_SIZE + 1);
        $hasMore = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        if (!$rows) {
            return [[], false, false];
        }

        // Probe the opposite side of the page because retention can remove the incoming cursor.
        $probe = (clone $query)->reset(Select::COLUMNS)->columns('event_id');
        $opposite = (bool) $this->read($probe, $newer ? '<' : '>', (int) $rows[0]['event_id'], !$newer, 1);

        return $newer ? [array_reverse($rows), $hasMore, $opposite] : [$rows, $opposite, $hasMore];
    }

    private function read(Select $query, string $operator, int $key, bool $ascending, int $limit): array
    {
        return $this->resource->getConnection()->fetchAll((clone $query)
            ->where('event_id ' . $operator . ' ?', $key)
            ->order($ascending ? 'event_id ASC' : 'event_id DESC')
            ->limit($limit));
    }

    private function select(array $columns): Select
    {
        return $this->resource->getConnection()->select()
            ->from($this->resource->getTableName('kramkit_admin_activity_event'), $columns);
    }
}
