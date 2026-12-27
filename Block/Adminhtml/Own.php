<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Block\Adminhtml;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * The store's staff are not its shoppers, as the stats tools stores know
 * already treat them: a browser that opens the admin with an admin session
 * carries the storefront script's mark (the quick start's link sets the
 * same one), so its visits and test orders stay out of recapi's numbers.
 * Admin pages are never cached; the storefront's pages stay the same for
 * everyone and the script reads the mark in the browser. An admin on
 * another origin than the store can't reach the store's storage: the
 * module's settings then give the link (OwnLine).
 */
class Own extends AbstractBlock
{
    /** What the script keeps on the shop's own browser (sdk/js ownBrowser). */
    public const MARK = 'recapi:own';

    public function __construct(
        Context $context,
        private readonly Session $auth,
        private readonly SecureHtmlRenderer $secureRenderer,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _toHtml(): string
    {
        // The login page renders in the admin too.
        if (!$this->auth->isLoggedIn()) {
            return '';
        }
        $script = 'try{localStorage.setItem(' . json_encode(self::MARK) . ",'1')}catch(e){}";
        return $this->secureRenderer->renderTag('script', [], $script, false);
    }
}
