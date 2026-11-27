<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Block\Adminhtml;

use Sutunam\CmsDataSync\Helper\ApiHelper;

/**
 * Data attribute of an admin button that sends a POST request with the form key
 *
 * The sync actions change data, so they accept POST only: the form key is checked, also when the admin URL secret
 * key is disabled. The button runs the "Sutunam_CmsDataSync/js/post-action" component: the URL and the texts are
 * its JSON config, escaped by the button, with no inline script.
 */
trait PostActionButtonTrait
{
    /**
     * "data_attribute" of a button that posts to the URL, after a confirmation when a message is given
     *
     * @param string $url
     * @param string|null $confirmMessage
     * @param string|null $confirmTitle
     * @return array{mage-init: array<string, array<string, string>>}
     */
    private function getPostActionDataAttribute(
        string $url,
        ?string $confirmMessage = null,
        ?string $confirmTitle = null
    ): array {
        $config = ['url' => $url];
        if ($confirmMessage !== null) {
            $config['confirmMessage'] = $confirmMessage;
            $config['confirmTitle'] = (string)$confirmTitle;
        }

        return ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => $config]];
    }

    /**
     * "data_attribute" of the Pull/Push button of an edit screen, with a confirmation
     *
     * The sync replaces the content of the item here (pull) or on the remote host (push).
     *
     * @param string $url
     * @param string $action pull or push
     * @param string $siteName name of the remote host
     * @return array{mage-init: array<string, array<string, string>>}
     */
    private function getSyncItemDataAttribute(string $url, string $action, string $siteName): array
    {
        $message = $action === ApiHelper::REQUEST_SYNC_TYPE_PULL
            ? __('Pull this item from %1? Its content here will be replaced.', $siteName)
            : __('Push this item to %1? Its content on %1 will be replaced.', $siteName);

        return $this->getPostActionDataAttribute($url, (string)$message, (string)__('Confirmation'));
    }
}
