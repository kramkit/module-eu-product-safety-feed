<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;

class Connections
{
    public function __construct(
        private readonly DeploymentConfig $config,
        private readonly Http $http
    ) {
    }

    public function open(string $name, string $channel, array $target, bool $write): Gateway
    {
        $all = $this->config->get('kramkit_safety_direct', []);
        $settings = $all[$name] ?? null;
        if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $name) || !is_array($settings)
            || ($settings['enabled'] ?? null) !== true || ($settings['channel'] ?? null) !== $channel
            || !in_array($channel, ['allegro', 'ebay'], true)
            || !in_array($target['environment'] ?? null, ['sandbox', 'production'], true)
        ) {
            throw new LocalizedException(__('Choose an enabled marketplace connection for this channel.'));
        }
        foreach (['environment', 'account', 'marketplace', 'store', 'locale'] as $field) {
            if (!isset($settings[$field]) || $settings[$field] !== ($target[$field] ?? null)) {
                throw new LocalizedException(__('The connection does not authorize the requested %1.', $field));
            }
        }
        if ($write && ($channel !== 'allegro' || ($settings['allow_writes'] ?? null) !== true)) {
            throw new LocalizedException(__('Safety updates are disabled for this connection.'));
        }
        $key = $settings['token_env'] ?? '';
        $token = is_string($key) && preg_match('/^[A-Z][A-Z0-9_]{2,127}$/D', $key) ? getenv($key) : false;
        if (!is_string($token) || !preg_match('/^[\x21-\x7e]+$/D', $token)) {
            throw new LocalizedException(__('Configure a valid access token in the connection environment.'));
        }
        return new Gateway($this->http, $channel, $target['environment'], $token, $write);
    }
}
