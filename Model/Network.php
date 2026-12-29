<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\Http;

class Network
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ScopeConfigInterface $config,
        private readonly DeploymentConfig $deployment,
        private readonly Session $session
    ) {
    }

    public function sessionReference(): ?int
    {
        // The numeric row reference is distinct from the authentication cookie.
        return (int) $this->session->getAdminSessionInfoId() ?: null;
    }

    public function expiresAt(): string
    {
        $days = (int) $this->config->getValue('kramkit_admin_activity/network/days');
        return gmdate('Y-m-d H:i:s', time() + max(1, min(365, $days)) * 86400);
    }

    public function address(): ?string
    {
        if (!$this->request instanceof Http || !$this->config->isSetFlag('kramkit_admin_activity/network/enabled')) {
            return null;
        }
        return $this->resolve(
            (string) $this->request->getServer('REMOTE_ADDR'),
            (string) $this->request->getServer('HTTP_X_FORWARDED_FOR'),
            (array) $this->deployment->get('kramkit/activity/trusted_proxies', [])
        );
    }

    public function resolve(string $peer, string $forwarded, array $trusted): ?string
    {
        if (!filter_var($peer, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (!in_array($peer, $trusted, true)) {
            return $peer;
        }
        if (strlen($forwarded) > 1024) {
            return null;
        }
        foreach (array_reverse(explode(',', $forwarded)) as $hop) {
            $hop = trim($hop);
            if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                return null;
            }
            if (!in_array($hop, $trusted, true)) {
                return $hop;
            }
        }
        return null;
    }
}
