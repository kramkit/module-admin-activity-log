<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\FieldChanges;

class ChangeWriter
{
    public function __construct(
        private readonly Context $context,
        private readonly EventRecorder $recorder,
        private readonly FieldChanges $diff
    ) {
    }

    public function writeProducts(array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }
        $this->recorder->recordProducts(
            $this->productChanges($before, $after),
            $this->context->actorId(),
            $this->context->actorName()
        );
    }

    private function productChanges(array $before, array $after): \Generator
    {
        foreach ($before + $after as $id => $row) {
            $prior = $before[$id] ?? [];
            $current = $after[$id] ?? [];
            if ($prior === $current) {
                continue;
            }
            $event = match (true) {
                !$prior => 'product.created',
                !$current => 'product.deleted',
                default => 'product.updated',
            };
            $sku = $current['default/0']['sku'] ?? $prior['default/0']['sku'] ?? null;
            foreach ($this->diff->byScope($prior, $current) as $scope => $changes) {
                yield [$event, (string) $id, $changes, $scope, $sku];
            }
        }
    }

    public function write(string $type, string $id, array $before, array $after, ?string $event = null): void
    {
        if ($before === $after) {
            return;
        }
        $event ??= $type . match (true) {
            $before === [] => '.created',
            $after === [] => '.deleted',
            default => '.updated',
        };
        foreach ($this->diff->byScope($before, $after) as $scope => $changes) {
            $productSku = match ($type) {
                'product' => $after['default/0']['sku'] ?? $before['default/0']['sku'] ?? null,
                'source_item' => $after[$scope]['sku'] ?? $before[$scope]['sku'] ?? null,
                default => null,
            };
            $this->recorder->record(
                $event,
                'success',
                $this->context->actorId(),
                $this->context->actorName(),
                $type,
                $id,
                $changes,
                $scope,
                $productSku
            );
        }
    }
}
