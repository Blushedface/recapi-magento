<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Recapi\Recommendations\Model\FirstSync;
use Recapi\Recommendations\Model\Site;

/**
 * A secret key saved in the settings: the store it is saved on is the shop,
 * even a staging site trying recapi first (Site). Any other field saved
 * leaves the kept host alone, so a copy stays paused. The event's
 * changed_paths can't tell: every save posts the key's mask (******), which
 * never equals the stored ciphertext. The key typed is what the field's own
 * backend model (Encrypted) saves: a value that is not the mask.
 */
class KeySaved implements ObserverInterface
{
    public function __construct(private readonly Site $site, private readonly RequestInterface $request, private readonly FirstSync $firstSync)
    {
    }

    public function execute(Observer $observer): void
    {
        $groups = $this->request->getParam('groups');
        $key = is_array($groups) ? ($groups['general']['fields']['secret_key']['value'] ?? null) : null;
        if (is_string($key) && trim($key) !== '' && preg_match('/^\*+$/', $key) !== 1) {
            $this->site->keep();
            // The catalog within 15 minutes rather than tonight.
            $this->firstSync->ask();
        }
    }
}
