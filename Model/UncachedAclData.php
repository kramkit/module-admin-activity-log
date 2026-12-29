<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\Acl\Data\CacheInterface;

/** The review workers load current role assignments and grants from Magento. */
class UncachedAclData implements CacheInterface
{
    public function test($identifier): bool
    {
        return false;
    }

    public function load($identifier): bool
    {
        return false;
    }

    public function save($data, $identifier, array $tags = [], $lifeTime = null): bool
    {
        return false;
    }

    public function remove($identifier): bool
    {
        return true;
    }

    public function clean($mode = 'all', array $tags = []): bool
    {
        return true;
    }

    public function getBackend()
    {
        throw new \LogicException('The ACL data adapter has no cache backend.');
    }

    public function getLowLevelFrontend()
    {
        throw new \LogicException('The ACL data adapter has no cache frontend.');
    }
}
