<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Block\Adminhtml;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\UrlInterface;

/**
 * One line on the module's settings: the admin marks this browser (Own),
 * unless it runs on another origin than the store, where the quick start's
 * link marks each browser instead.
 */
class OwnLine extends Field
{
    public function render(AbstractElement $element): string
    {
        return '<tr id="row_' . $this->escapeHtmlAttr($element->getHtmlId()) . '"><td colspan="4"><p>'
            . $this->line() . '</p></td></tr>';
    }

    private function line(): string
    {
        $secure = $this->getRequest()->isSecure();
        $store = (string) $this->_storeManager->getDefaultStoreView()?->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure);
        $admin = (string) $this->_urlBuilder->getBaseUrl();
        if ($store === '' || self::origin($admin) === self::origin($store)) {
            return $this->escapeHtml('Your own visits are not counted.');
        }
        $link = $store . (str_contains($store, '?') ? '&' : '?') . 'recapi_own=1';
        return $this->escapeHtml('Your own visits are not counted once you open')
            . ' <a href="' . $this->escapeUrl($link) . '" target="_blank" rel="noopener">'
            . $this->escapeHtml('your store from this link') . '</a> '
            . $this->escapeHtml('in each browser you use.');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . $port;
    }
}
