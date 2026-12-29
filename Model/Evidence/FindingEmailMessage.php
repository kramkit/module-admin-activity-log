<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use KramKit\AdminActivityLog\Controller\Adminhtml\Finding\Email;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Validator\EmailAddress;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;

class FindingEmailMessage
{
    public function __construct(
        private readonly UserFactory $users,
        private readonly UserResource $userResource,
        private readonly Builder $acl,
        private readonly ScopeConfigInterface $config,
        private readonly FrontNameResolver $admin,
        private readonly TransportBuilderFactory $transport
    ) {
    }

    public function recipientAddress(int $recipientId): ?string
    {
        $user = $this->users->create();
        $this->userResource->load($user, $recipientId);
        $role = $user->getId() && $user->getIsActive() ? $user->getAclRole() : null;
        if (!$role) {
            return null;
        }
        $acl = $this->acl->resetRuntimeAcl()->getAcl();
        if (!$acl->hasRole($role)
            || !$acl->isAllowed($role, 'KramKit_AdminActivityLog::view')
            || !$acl->isAllowed($role, Email::ADMIN_RESOURCE)
        ) {
            return null;
        }
        $address = (string) $user->getEmail();
        return (new EmailAddress())->isValid($address) ? $address : null;
    }

    public function prepare(string $recipient, int $findingId, string $rule): TransportInterface
    {
        if ($this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE)) {
            throw new \RuntimeException('Magento email communications are disabled.');
        }
        $category = Rules::label($rule);

        return $this->transport->create()
            ->setTemplateIdentifier('kramkit_activity_finding_email')
            ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
            ->setTemplateVars([
                'finding_id' => $findingId,
                'category' => (string) ($category instanceof Phrase ? $category : __('Activity pattern detected')),
                'finding_url' => $this->findingUrl($findingId),
            ])
            ->setFromByScope('general', Store::DEFAULT_STORE_ID)
            ->addTo($recipient)
            ->getTransport();
    }

    private function findingUrl(int $findingId): string
    {
        $custom = $this->config->isSetFlag(FrontNameResolver::XML_PATH_USE_CUSTOM_ADMIN_URL);
        $base = (string) $this->config->getValue(
            $custom ? FrontNameResolver::XML_PATH_CUSTOM_ADMIN_URL : Store::XML_PATH_SECURE_BASE_URL
        );
        $parts = parse_url($base);
        $front = (string) $this->admin->getFrontName();
        if (!filter_var($base, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !preg_match('/^[A-Za-z0-9_-]+$/D', $front)
        ) {
            throw new \RuntimeException('Configure an absolute HTTPS Admin URL to send finding email.');
        }

        $index = $this->config->isSetFlag(Store::XML_PATH_USE_REWRITES) ? '' : 'index.php/';
        return rtrim($base, '/') . '/' . $index . $front . '/' . Email::ROUTE . '/finding_id/' . $findingId . '/';
    }
}
