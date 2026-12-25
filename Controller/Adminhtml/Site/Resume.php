<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Controller\Adminhtml\Site;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Controller\ResultInterface;
use Recapi\Recommendations\Model\Site;

/**
 * The paused line's button (Block\Adminhtml\Paused): today's host is the
 * shop's. Its orders and product changes go at once, its catalog with the
 * next nightly job.
 */
class Resume extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Recapi_Recommendations::config';

    public function __construct(Context $context, private readonly Site $site, private readonly TypeListInterface $caches)
    {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $this->site->keep();
        // The copy's pages were cached without the storefront's script.
        $this->caches->cleanType('full_page');
        $this->messageManager->addSuccessMessage((string) __('Recapi runs here again. Your catalog goes tonight.'));
        return $this->resultRedirectFactory->create()->setPath('adminhtml/system_config/edit', ['section' => 'recapi']);
    }
}
