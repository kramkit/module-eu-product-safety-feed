<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use Magento\Framework\Exception\LocalizedException;

class EbayChannel implements ChannelInterface
{
    private const LOCALES = [
        'EBAY_AT' => ['de_AT'],
        'EBAY_BE' => ['nl_BE', 'fr_BE'],
        'EBAY_DE' => ['de_DE'],
        'EBAY_ES' => ['es_ES'],
        'EBAY_FR' => ['fr_FR'],
        'EBAY_GB' => ['en_GB'],
        'EBAY_IE' => ['en_IE'],
        'EBAY_IT' => ['it_IT'],
        'EBAY_NL' => ['nl_NL'],
        'EBAY_PL' => ['pl_PL'],
    ];

    public function __construct(private readonly EbayRegulatory $regulatory)
    {
    }

    public function inspect(Gateway $api, array $target, array $approved, array $panel): array
    {
        $locale = $target['locale'];
        $marketplace = $target['marketplace'];
        $sku = $target['sku'];
        $offerId = $target['offer_id'];
        $listingId = $approved['ebay_listing_id'] ?? null;
        if (!in_array($locale, self::LOCALES[$marketplace] ?? [], true)) {
            throw new LocalizedException(__('Choose a supported eBay marketplace and its exact locale.'));
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $offerId) !== 1 || !$this->isListingId($listingId)
            || trim($sku) === '' || in_array($sku, ['.', '..'], true) || mb_strlen($sku, 'UTF-8') > 50
        ) {
            throw new LocalizedException(__('Provide the exact eBay offer ID and listing ID and a valid Inventory SKU.'));
        }

        $expected = $this->regulatory->expected($approved, $panel);
        $account = $api->get('/commerce/identity/v1/user');
        $this->requireScope($account['userId'] ?? null, $target['account'], 'identity.userId');

        $headers = ['Accept-Language' => str_replace('_', '-', $locale)];
        $offer = $api->get('/sell/inventory/v1/offer/' . rawurlencode($offerId), [], $headers);
        $this->requireScope($offer['offerId'] ?? null, $offerId, 'offer.offerId');
        $this->requireScope($offer['sku'] ?? null, $sku, 'offer.sku');
        $this->requireScope($offer['marketplaceId'] ?? null, $marketplace, 'offer.marketplaceId');
        $this->requireScope($offer['status'] ?? null, 'PUBLISHED', 'offer.status');
        $listing = is_array($offer['listing'] ?? null) ? $offer['listing'] : [];
        $this->requireScope($listing['listingId'] ?? null, $listingId, 'offer.listing.listingId');
        $this->requireScope($listing['listingStatus'] ?? null, 'ACTIVE', 'offer.listing.listingStatus');

        // getOffer omits locale. The Inventory record connects the exact SKU to its stored content language.
        $item = $api->get('/sell/inventory/v1/inventory_item/' . rawurlencode($sku), [], $headers);
        $this->requireScope($item['sku'] ?? null, $sku, 'inventoryItem.sku');
        $this->requireScope($item['locale'] ?? null, $locale, 'inventoryItem.locale');

        $observed = $offer['regulatory'] ?? [];
        $differences = $this->regulatory->differences($expected, $observed, $panel);
        $result = [
            'differences' => $differences,
            'before' => [
                'listingId' => $listingId,
                'inventoryLocale' => $locale,
                'regulatoryDigest' => hash('sha256', json_encode($observed, JSON_THROW_ON_ERROR)),
            ],
            'change' => null,
        ];
        if ($differences !== []) {
            $result['reason'] = (string)__('eBay Inventory updates replace the entire offer. Review the supported GPSR fields in the listing’s managing integration.');
            $result['suggestion'] = ['regulatory' => $expected];
        }
        return $result;
    }

    public function send(Gateway $api, array $target, array $change): void
    {
        throw new LocalizedException(__('eBay Inventory updates replace the entire offer. Direct GPSR submission is unavailable.'));
    }

    private function requireScope(mixed $observed, string $expected, string $field): void
    {
        if ($observed !== $expected) {
            throw new LocalizedException(__('The eBay response does not match the approved destination at %1.', $field));
        }
    }

    private function isListingId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,31}$/D', $value) === 1;
    }
}
