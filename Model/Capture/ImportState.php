<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class ImportState implements ResetAfterRequestInterface
{
    private bool $active = false;
    private bool $productImport = false;
    private array $pending = [];

    public function active(): bool
    {
        return $this->active;
    }

    public function run(callable $operation): mixed
    {
        $this->active = true;
        try {
            return $operation();
        } finally {
            $this->_resetState();
        }
    }

    public function setEntity(string $entity): void
    {
        $this->productImport = $this->active && $entity === 'catalog_product';
    }

    public function isProductImport(): bool
    {
        return $this->productImport;
    }

    public function setPending(array $pending): void
    {
        $this->pending = $pending;
    }

    public function takePending(): array
    {
        $pending = $this->pending;
        $this->pending = [];
        return $pending;
    }

    public function _resetState(): void
    {
        $this->active = false;
        $this->productImport = false;
        $this->pending = [];
    }

    public function skus(array $bunch): array
    {
        return array_values(array_filter(array_column($bunch, 'sku'), static fn ($sku) => is_string($sku) && $sku !== ''));
    }
}
