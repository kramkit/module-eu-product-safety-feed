<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\Exception\LocalizedException;
use Psr\Http\Message\ResponseInterface;

class Gateway
{
    private const MAX_BYTES = 5242880;
    private const ALLEGRO = 'application/vnd.allegro.public.v1+json';

    public function __construct(
        private readonly Http $http,
        private readonly string $channel,
        private readonly string $environment,
        #[\SensitiveParameter] private readonly string $token,
        private readonly bool $write
    ) {
    }

    public function get(string $path, array $query = [], array $headers = []): array
    {
        $response = $this->request('GET', $path, $headers, ['query' => $query]);
        $raw = (string)$response->getBody();
        if ($response->getStatusCode() !== 200 || strlen($raw) > self::MAX_BYTES || !str_starts_with(ltrim($raw), '{')) {
            throw new LocalizedException(__('Expected a bounded JSON object from the marketplace.'));
        }
        try {
            $data = json_decode($raw, true, 48, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LocalizedException(__('The marketplace returned unreadable JSON.'));
        }
        if (!$data || isset($data['error']) || !empty($data['errors'])) {
            throw new LocalizedException(__('The marketplace did not return the requested record.'));
        }
        return $data;
    }

    public function put(string $path, array $body, array $headers = []): void
    {
        if (!$this->write || $this->channel !== 'allegro'
            || !preg_match('#^/sale/offer-modification-commands/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$#D', $path)
        ) {
            throw new LocalizedException(__('This connection cannot submit that update.'));
        }
        $response = $this->request('PUT', $path, ['Content-Type' => self::ALLEGRO] + $headers, ['json' => $body]);
        if ($response->getStatusCode() !== 201) {
            throw new LocalizedException(__('The marketplace did not confirm command registration.'));
        }
    }

    private function request(string $method, string $path, array $headers, array $options): ResponseInterface
    {
        $identity = $path === '/commerce/identity/v1/user';
        $sandbox = $this->environment === 'sandbox';
        if ($this->channel === 'allegro'
            && preg_match('#^/(?:me|sale/(?:responsible-producers|responsible-persons|product-offers|offer-modification-commands)/[a-z0-9-]+)$#Di', $path)
        ) {
            $host = $sandbox ? 'api.allegro.pl.allegrosandbox.pl' : 'api.allegro.pl';
            $accept = self::ALLEGRO;
        } elseif ($this->channel === 'ebay' && ($identity
            || preg_match('#^/sell/inventory/v1/(?:offer|inventory_item)/[A-Za-z0-9_.~%-]+$#D', $path)
        ) && !in_array(rawurldecode(basename($path)), ['.', '..'], true)) {
            $host = ($identity ? 'apiz' : 'api') . ($sandbox ? '.sandbox' : '') . '.ebay.com';
            $accept = 'application/json';
        } else {
            throw new LocalizedException(__('Unsupported marketplace endpoint.'));
        }
        $options['headers'] = ['Accept' => $accept] + $headers;
        $options['progress'] = static function ($total, $received): void {
            if (max($total, $received) > self::MAX_BYTES) {
                throw new LocalizedException(__('The marketplace response exceeded the size limit.'));
            }
        };
        return $this->http->request($method, 'https://' . $host . $path, $this->token, $options);
    }
}
