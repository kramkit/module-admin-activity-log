<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

use KramKit\AdminActivityLog\Model\Evidence\Rules;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

class CheckoutReport
{
    public const VIEW_LIMIT = 25;

    // Magento's unsigned SMALLINT store ID permits at most 65,535 storefront views.
    private const MAX_PAGE = 2622;

    public function __construct(
        private readonly Rules $rules,
        private readonly ResourceConnection $resource,
        private readonly StoreRepositoryInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function forEvent(array $event, mixed $requestedPage = null): ?array
    {
        $path = $event['entity_id'] ?? null;
        if (($event['entity_type'] ?? null) !== 'config' || !is_string($path)
            || !isset($event['event_type'], $event['outcome']) || !is_string($event['scope'] ?? null)
        ) {
            return null;
        }
        $kind = CheckoutValue::kind($path);
        if ($kind === null) {
            return null;
        }
        $event['changes'] = is_string($event['changes'] ?? null)
            ? json_decode($event['changes'], true)
            : ($event['changes'] ?? null);
        $signal = $this->rules->signal($event);
        if (($signal[0] ?? null) !== Rules::CHECKOUT) {
            return null;
        }

        $scope = $event['scope'];
        [$type, $id] = explode('/', $scope);
        $page = $this->pageNumber($requestedPage);
        $report = ['state' => 'available', 'path' => $path, 'kind' => $kind, 'scope' => $scope];

        try {
            $scopes = $this->currentViews($type, (int) $id, $page);
            if ($type !== 'default' && $scopes === []
                && ($page === 1 || $this->currentViews($type, (int) $id, 1, 1) === [])
            ) {
                return ['state' => 'missing'] + $report;
            }
            $views = array_slice(
                array_filter($scopes, static fn (array $row): bool => $row['store_id'] !== null),
                0,
                self::VIEW_LIMIT
            );
            $stored = $this->storedRows($path, $kind, $type, (int) $id, $views);
        } catch (\Throwable) {
            // An unavailable current report must leave the historical event readable.
            return ['state' => 'unavailable'] + $report;
        }

        $after = $event['changes']['value'];
        $current = $stored[$scope] ?? CheckoutValue::MISSING;
        $report['current'] = $current;
        $report['history_comparison'] = CheckoutValue::recordedComparison(
            CheckoutValue::stored($kind, $after['after']),
            $after['after_exists'],
            $current
        );
        $report['page'] = $page;
        $report['has_next'] = count($scopes) > self::VIEW_LIMIT;
        $report['views'] = [];
        foreach ($views as $view) {
            $report['views'][] = $this->view($view, $stored, $path, $kind, $scope);
        }
        return $report;
    }

    private function pageNumber(mixed $input): int
    {
        if (!is_int($input) && (!is_string($input) || preg_match('/^[1-9][0-9]{0,3}$/D', $input) !== 1)) {
            return 1;
        }
        $page = (int) $input;
        return $page >= 1 && $page <= self::MAX_PAGE ? $page : 1;
    }

    private function currentViews(string $type, int $id, int $page, int $limit = self::VIEW_LIMIT + 1): array
    {
        $db = $this->resource->getConnection();
        $website = $this->resource->getTableName('store_website');
        $store = $this->resource->getTableName('store');
        $websiteColumns = ['website_id', 'website_name' => 'name'];
        $storeColumns = ['store_id', 'store_name' => 'name', 'store_code' => 'code', 'is_active'];
        $query = $db->select();
        if ($type === 'websites') {
            // A left join preserves an existing website with no store views.
            $query->from(['site' => $website], $websiteColumns)
                ->joinLeft(
                    ['store_view' => $store],
                    'store_view.website_id = site.website_id AND store_view.store_id > 0',
                    $storeColumns
                )
                ->where('site.website_id = ?', $id);
        } else {
            $query->from(['store_view' => $store], $storeColumns)
                ->join(['site' => $website], 'site.website_id = store_view.website_id', $websiteColumns)
                ->where('store_view.store_id > 0')
                ->where('site.website_id > 0');
            if ($type === 'stores') {
                $query->where('store_view.store_id = ?', $id);
            }
        }
        $query->order('store_view.store_id ASC')->limit($limit, ($page - 1) * self::VIEW_LIMIT);
        return $db->fetchAll($query);
    }

    private function storedRows(string $path, string $kind, string $type, int $id, array $views): array
    {
        $ids = ['default' => [0]];
        $ids[$type][$id] = $id;
        foreach ($views as $view) {
            $websiteId = (int) $view['website_id'];
            $storeId = (int) $view['store_id'];
            $ids['websites'][$websiteId] = $websiteId;
            $ids['stores'][$storeId] = $storeId;
        }

        $db = $this->resource->getConnection();
        $conditions = [];
        foreach ($ids as $scope => $scopeIds) {
            $conditions[] = '(' . $db->quoteInto('scope = ?', $scope)
                . ' AND ' . $db->quoteInto('scope_id IN (?)', array_values($scopeIds)) . ')';
        }
        $query = $db->select()
            ->from($this->resource->getTableName('core_config_data'), ['path', 'scope', 'scope_id', 'value'])
            ->where('path = ?', $path)
            ->where('(' . implode(' OR ', $conditions) . ')');

        $stored = [];
        foreach ($db->fetchAll($query) as $row) {
            // Database collation can give case-insensitive matches for path or scope.
            if ($row['path'] === $path && isset($ids[$row['scope']][(int) $row['scope_id']])) {
                $stored[$row['scope'] . '/' . (int) $row['scope_id']] = CheckoutValue::stored($kind, $row['value']);
            }
        }
        return $stored;
    }

    private function view(array $view, array $stored, string $path, string $kind, string $capturedScope): array
    {
        $chain = ['stores/' . $view['store_id'], 'websites/' . $view['website_id'], 'default/0'];
        $source = null;
        foreach ($chain as $scope) {
            if (isset($stored[$scope])) {
                $source = $scope;
                break;
            }
        }
        $physical = $source === null ? CheckoutValue::MISSING : $stored[$source];
        $resolved = $this->resolvedValue($view, $path, $kind);
        $relation = match (true) {
            $source === null => 'none',
            $source === $capturedScope => 'recorded',
            array_search($source, $chain, true) < array_search($capturedScope, $chain, true) => 'override',
            default => 'inherited',
        };
        return $view + [
            'source' => $source,
            'relation' => $relation,
            'stored' => $physical,
            'resolved' => $resolved,
            'comparison' => CheckoutValue::resolvedComparison($physical, $resolved),
        ];
    }

    private function resolvedValue(array $view, string $path, string $kind): array
    {
        $unavailable = ['state' => 'unavailable', 'value' => null];
        $id = (int) $view['store_id'];
        try {
            $store = $this->stores->getById($id);
            if ((int) $store->getId() !== $id || $store->getCode() !== $view['store_code']
                || (int) $store->getWebsiteId() !== (int) $view['website_id']
            ) {
                return ['state' => 'scope_mismatch', 'value' => null];
            }
        } catch (NoSuchEntityException) {
            return ['state' => 'scope_missing', 'value' => null];
        } catch (\Throwable) {
            return $unavailable;
        }
        try {
            return CheckoutValue::resolved($kind, $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $id));
        } catch (\Throwable) {
            return $unavailable;
        }
    }
}
