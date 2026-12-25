<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;

/**
 * The bar above every admin page while the module is paused (Site). A shop
 * that moved its default store view to a new domain pauses too, and its
 * settings page, the only other place that says so, is rarely opened: without
 * this it would learn from the events-stopped mail a day later. Shown only to
 * the users who may press the settings' button, as Magento's own messages
 * follow their pages' permissions.
 */
class PausedMessage implements MessageInterface
{
    public function __construct(
        private readonly Site $site,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $urls,
        private readonly Escaper $escaper,
    ) {
    }

    /** Kept in admin_system_messages while shown; Magento drops the row once it is not. */
    public function getIdentity(): string
    {
        return 'recapi_paused';
    }

    public function isDisplayed(): bool
    {
        return $this->authorization->isAllowed('Recapi_Recommendations::config') && $this->site->paused();
    }

    public function getText(): string
    {
        $settings = $this->urls->getUrl('adminhtml/system_config/edit', ['section' => 'recapi']);
        return $this->escaper->escapeHtml($this->site->sentence()) . ' <a href="'
            . $this->escaper->escapeHtmlAttr($settings) . '">'
            . $this->escaper->escapeHtml('Moved your shop? Open Recapi\'s settings.') . '</a>';
    }

    /** Critical: the admin's bar shows the text itself, not only a count. */
    public function getSeverity(): int
    {
        return self::SEVERITY_CRITICAL;
    }
}
