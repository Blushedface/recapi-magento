<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Data\Form\Element\Renderer\RendererInterface;
use Recapi\Recommendations\Model\Site;

/**
 * The first lines of the module's settings on a staging copy (Site): one
 * sentence and one button, nothing at all elsewhere. The settings are one
 * form already: a form inside it would be dropped by the browser, and the
 * admin's validation submits the form with its own action, dropping a
 * button's formaction. So the button asks the form widget to save to the
 * resume action, as Magento's own buttons pick theirs.
 */
class Paused extends Template implements RendererInterface
{
    public function __construct(Context $context, private readonly Site $site, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element): string
    {
        if (!$this->site->paused()) {
            return '';
        }
        $click = ['button' => ['event' => 'save', 'target' => '#config-edit-form',
            'eventData' => ['action' => $this->getUrl('recapi/site/resume')]]];
        return '<div class="message message-warning" id="recapi-paused"><p>' . $this->escapeHtml($this->site->sentence()) . '</p>'
            . '<p><button type="button" class="action-primary" data-mage-init="'
            . $this->escapeHtmlAttr((string) json_encode($click, JSON_UNESCAPED_SLASHES)) . '">'
            . $this->escapeHtml("This is my shop's new address") . '</button></p></div>';
    }
}
