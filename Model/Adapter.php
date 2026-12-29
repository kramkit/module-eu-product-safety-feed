<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;

class Adapter
{
    public function __construct(
        private readonly Allegro $allegro,
        private readonly StoreRepositoryInterface $stores,
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Coverage $coverage,
        private readonly Records $records
    ) {
    }

    public function preview(array $target, array $approved): array
    {
        $mapping = $this->allegro->mapping($target, $approved);
        return $this->listing($mapping, $this->publication($mapping));
    }

    public function publication(array $mapping): array
    {
        $item = $this->publications([$mapping])[0];
        if ($item instanceof LocalizedException) {
            throw $item;
        }
        return $item;
    }

    /** One bounded catalog and coverage read per page. Keep validation failures on the original lines. */
    public function publications(array $mappings): array
    {
        if (!$mappings) {
            return [];
        }
        $mapping = reset($mappings);
        $store = $this->stores->get($mapping['store']);
        $storeId = (int)$store->getId();
        if (!$storeId || $store->getCode() !== $mapping['store'] || !$store->getIsActive()
            || $this->scope->locale($storeId) !== $mapping['locale']
        ) {
            throw new LocalizedException(__('The exact active Magento store view and locale must match the mapping.'));
        }
        $items = $profiles = [];
        foreach ($mappings as $row) {
            if ($row['store'] !== $mapping['store'] || $row['locale'] !== $mapping['locale']) {
                throw new LocalizedException(__('Use one store view and locale for the entire batch.'));
            }
            $items[$row['sku']] = ['sku' => $row['sku'], 'identifier' => ''];
            $profiles[$row['profile_id']] = true;
        }
        $resolved = $this->catalog->resolve($storeId, array_values($items));
        $products = $bySku = [];
        foreach ($resolved as $product) {
            if ($product['id']) {
                $products[$product['id']] = $product;
                $bySku[$product['sku']] = $product['id'];
            }
        }
        $offers = $this->records->offers($storeId, array_keys($products));
        $reports = $products ? $this->coverage->page($storeId, $products) : [];
        $pins = count($profiles) > 1 ? $this->records->publicationPins($storeId, array_keys($profiles)) : [];
        $results = [];
        foreach ($mappings as $key => $row) {
            $id = $bySku[$row['sku']] ?? 0;
            try {
                if (!$id) {
                    throw new LocalizedException(__('The exact Magento SKU is missing from the selected store website.'));
                }
                $profileId = $row['profile_id'];
                if (count($profiles) === 1 && !isset($pins[$profileId])) {
                    $profile = $this->records->profile($profileId);
                    $pins[$profileId] = (int)$profile['store_id'] === $storeId ? (int)$profile['live_revision'] : 0;
                }
                $results[$key] = $this->checkedPanel(
                    $row,
                    $offers[$id] ?? [],
                    $reports[$id] ?? [],
                    (int)($pins[$profileId] ?? 0)
                );
            } catch (LocalizedException $error) {
                $results[$key] = $error;
            }
        }
        return $results;
    }

    private function checkedPanel(array $mapping, array $row, array $report, int $live): array
    {
        $profileId = $mapping['profile_id'];
        $revision = $mapping['revision'];
        if ((int)($row['profile_id'] ?? 0) !== $profileId || (int)($row['revision'] ?? 0) !== $revision
            || ($row['content']['locale'] ?? null) !== $mapping['locale']
            || ($row['content']['sku'] ?? null) !== $mapping['sku']
        ) {
            throw new LocalizedException(__('The mapped safety revision is not currently published for this SKU and store.'));
        }
        if (($report['profile'] ?? null) !== $profileId || ($report['revision'] ?? null) !== $revision
            || $live !== $revision
            || !is_array($row['content']['panel'] ?? null)
        ) {
            throw new LocalizedException(__('The current safety publication changed. Verify the pinned revision again.'));
        }
        $issues = array_values(array_diff($report['issues'], ['panel_disabled']));
        if ($issues) {
            throw new LocalizedException(__('Resolve the safety coverage findings before preparing a feed. %1', implode(', ', $issues)));
        }
        return $row['content']['panel'] + ['document_refs' => $row['content']['document_refs'] ?? ''];
    }

    public function listing(array $mapping, array $panel): array
    {
        return [
            'scope' => array_intersect_key($mapping, array_flip(['store', 'locale', 'environment', 'account', 'marketplace', 'sku'])),
            'profile_id' => $mapping['profile_id'],
            'revision' => $mapping['revision'],
            'listing' => $this->allegro->listing($mapping, $panel),
        ];
    }

    public function compare(array $target, array $approved, array $readBack, string $expectedOfferId): array
    {
        $preview = $this->preview($target, $approved);
        return $this->comparison($preview, $readBack, $expectedOfferId);
    }

    public function comparison(array $preview, array $readBack, string $expectedOfferId): array
    {
        $differences = $this->allegro->differences($preview, $readBack, $expectedOfferId);
        return [
            'status' => $differences ? 'different' : 'matched',
            'scope' => $preview['scope'],
            'profile_id' => $preview['profile_id'],
            'revision' => $preview['revision'],
            'offer_id' => $expectedOfferId,
            'differences' => $differences,
        ];
    }
}
