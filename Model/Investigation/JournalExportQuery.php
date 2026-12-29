<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

use KramKit\AdminActivityLog\Ui\Component\Listing\EventCollection;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;

class JournalExportQuery
{
    private const LISTING = 'kramkit_admin_activity_event_listing';
    private const NUMERIC_RANGES = ['event_id', 'actor_id', 'parent_event_id'];

    public function __construct(private readonly RequestInterface $request, private readonly Filter $listingFilter)
    {
    }

    /** @return array{list<string>, array<int|string, array>} */
    public function read(mixed $payload, array $columns, int $limit): array
    {
        try {
            $query = is_string($payload) && strlen($payload) <= 65536
                ? json_decode($payload, true, 5, JSON_THROW_ON_ERROR)
                : null;
        } catch (\JsonException) {
            throw $this->invalid();
        }
        if (!is_array($query) || array_diff(array_keys($query), ['filters', 'sorting']) !== []) {
            throw $this->invalid();
        }
        $filters = $query['filters'] ?? [];
        if ($filters === []) {
            throw new LocalizedException(__('Apply at least one journal filter before exporting.'));
        }
        if (!is_array($filters) || array_diff(array_keys($filters), $columns) !== []) {
            throw $this->invalid();
        }
        $expected = $this->expectedConditions($filters);
        $sorting = $query['sorting'] ?? [];
        if ($sorting !== [] && (!is_array($sorting)
            || count($sorting) !== 2
            || !in_array($sorting['field'] ?? null, $columns, true)
            || !is_string($sorting['direction'] ?? null)
            || !in_array(strtoupper($sorting['direction']), ['ASC', 'DESC'], true)
        )) {
            throw $this->invalid();
        }

        // Prepare the same listing components that interpret the Admin grid's applied filters.
        $this->request->setParams([
            'namespace' => self::LISTING,
            'filters' => $filters,
            'filters_modifier' => [],
            'sorting' => $sorting,
            'paging' => ['notLimits' => true],
        ]);
        $component = $this->listingFilter->getComponent();
        $this->listingFilter->prepareComponent($component);
        $provider = $component->getContext()->getDataProvider();
        $criteria = $provider->getSearchCriteria();
        $this->requireAppliedConditions($criteria, $expected);
        $criteria->setCurrentPage(1);
        $criteria->setPageSize($limit);

        $result = $provider->getSearchResult();
        if (!$result instanceof EventCollection) {
            throw new LocalizedException(__('The journal export data source is unavailable.'));
        }
        return [
            array_keys($filters),
            array_map(static fn ($item): array => $item->getData(), $result->getItems()),
        ];
    }

    private function expectedConditions(array $filters): array
    {
        $expected = [];
        foreach ($filters as $field => $value) {
            $numeric = in_array($field, self::NUMERIC_RANGES, true);
            if ($field !== 'occurred_at' && !$numeric) {
                if (!is_string($value) || $value === '' || strlen($value) > 2048) {
                    throw $this->invalid();
                }
                $expected[$field]['like'] = true;
                continue;
            }
            if (!is_array($value) || $value === [] || array_diff(array_keys($value), ['from', 'to']) !== []) {
                throw $this->invalid();
            }
            foreach ($value as $bound => $limit) {
                if ((!is_string($limit) && !is_int($limit)) || (string) $limit === '' || strlen((string) $limit) > 64
                    || ($numeric && !is_numeric($limit))
                ) {
                    throw $this->invalid();
                }
                $expected[$field][$bound === 'from' ? 'gteq' : 'lteq'] = true;
            }
        }
        return $expected;
    }

    private function requireAppliedConditions(SearchCriteriaInterface $criteria, array $expected): void
    {
        // Fail closed when the grid parser discards an input, such as an invalid date.
        foreach ($criteria->getFilterGroups() as $group) {
            $filters = $group->getFilters();
            if (count($filters) !== 1) {
                throw $this->invalid();
            }
            $filter = reset($filters);
            $field = $filter->getField();
            $condition = $filter->getConditionType();
            if (!isset($expected[$field][$condition])) {
                throw $this->invalid();
            }
            unset($expected[$field][$condition]);
            if ($expected[$field] === []) {
                unset($expected[$field]);
            }
        }
        if ($expected !== []) {
            throw $this->invalid();
        }
    }

    private function invalid(): LocalizedException
    {
        return new LocalizedException(__('Check the applied journal filters and sorting, then try again.'));
    }
}
