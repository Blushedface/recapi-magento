<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;

/**
 * The bar above every admin page once deleted customers have waited a day
 * to be erased at recapi (Erasures), where a paused module says so too:
 * nothing shows while erasures go through.
 */
class ErasureMessage implements MessageInterface
{
    public function __construct(
        private readonly Erasures $erasures,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $urls,
        private readonly Escaper $escaper,
    ) {
    }

    public function getIdentity(): string
    {
        return 'recapi_erasures';
    }

    public function isDisplayed(): bool
    {
        return $this->authorization->isAllowed('Recapi_Recommendations::config') && $this->erasures->late() !== null;
    }

    public function getText(): string
    {
        $late = $this->erasures->late();
        if ($late === null) {
            return '';
        }
        $settings = $this->urls->getUrl('adminhtml/system_config/edit', ['section' => 'recapi']);
        return $this->escaper->escapeHtml(sprintf(
            'Recapi has not erased the customers deleted since %s yet: %s. The module keeps trying.',
            gmdate('j M Y', $late['since']),
            $late['error'],
        )) . ' <a href="' . $this->escaper->escapeHtmlAttr($settings) . '">'
            . $this->escaper->escapeHtml('Open Recapi\'s settings.') . '</a>';
    }

    public function getSeverity(): int
    {
        return self::SEVERITY_MAJOR;
    }
}
