<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model;

use Magento\Framework\Exception\LocalizedException;

class Allegro
{
    private const LOCALES = [
        'allegro-pl' => 'pl_PL',
        'allegro-cz' => 'cs_CZ',
        'allegro-sk' => 'sk_SK',
        'allegro-hu' => 'hu_HU',
    ];
    private const UUID = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';
    private const NUMERIC_ID = '/^[1-9][0-9]{0,24}$/D';

    public function mapping(array $target, array $approved): array
    {
        $keys = ['store', 'locale', 'environment', 'account', 'marketplace', 'sku'];
        $scope = [];
        foreach ($keys as $key) {
            $value = $target[$key] ?? null;
            if (!is_string($value) || $value === '' || ($approved[$key] ?? null) !== $value) {
                throw new LocalizedException(__('The approved mapping does not match the requested %1.', $key));
            }
            $scope[$key] = $value;
        }
        $this->validateDestination($scope);
        if (!$this->text($scope['sku'], 64) || trim($scope['sku']) !== $scope['sku']) {
            throw new LocalizedException(__('Enter a valid Allegro destination, Magento store, locale and exact SKU.'));
        }
        $producer = $approved['responsible_producer_id'] ?? null;
        $person = $approved['responsible_person_id'] ?? null;
        if (!$this->positiveInt($approved['profile_id'] ?? null) || !$this->positiveInt($approved['revision'] ?? null)
            || !$this->text($approved['approval_reference'] ?? null, 255)
            || ($approved['text_only_reviewed'] ?? null) !== true
            || !$this->isContactId($producer)
            || (array_key_exists('responsible_person_id', $approved) && !$this->isContactId($person))
        ) {
            throw new LocalizedException(__('Provide the approved profile revision, approval reference and seller contact IDs.'));
        }
        return $scope + [
            'profile_id' => $approved['profile_id'],
            'revision' => $approved['revision'],
            'responsible_producer_id' => $producer,
            'responsible_person_id' => $person,
        ];
    }

    public function listing(array $mapping, array $publicPanel): array
    {
        $manufacturer = $publicPanel['manufacturer_name'] ?? null;
        $warnings = $publicPanel['warnings'] ?? '';
        $hasResponsiblePerson = ($publicPanel['responsible_name'] ?? '') !== '';
        if (!$this->text($manufacturer, 255) || $hasResponsiblePerson !== ($mapping['responsible_person_id'] !== null)) {
            throw new LocalizedException(__('Match the seller contact IDs to the contact roles in the published revision.'));
        }
        if (!is_string($warnings) || ($warnings !== '' && !$this->text($warnings, 5000, true))) {
            throw new LocalizedException(__('Published safety information exceeds the Product Feed text limits.'));
        }
        $listing = ['responsible_producer_id' => $mapping['responsible_producer_id']];
        if ($hasResponsiblePerson) {
            $listing['responsible_person_id'] = $mapping['responsible_person_id'];
        }
        if ($warnings !== '') {
            $listing['safety_information'] = trim($warnings);
        }
        return $listing;
    }

    public function differences(array $preview, array $observation, string $expectedOfferId): array
    {
        if (!$this->isNumericId($expectedOfferId)) {
            throw new LocalizedException(__('Enter the exact numeric Allegro offer ID to compare.'));
        }
        $scope = $preview['scope'];
        $this->validateSeller($scope, $observation);
        $offer = $observation['offer'] ?? null;
        $entries = $offer['productSet'] ?? null;
        $observedFields = [
            'offer.id' => [$offer['id'] ?? null, $expectedOfferId],
            'offer.external.id' => [$offer['external']['id'] ?? null, $scope['sku']],
            'offer.language' => [$offer['language'] ?? null, str_replace('_', '-', $scope['locale'])],
            'offer.publication.marketplaces.base.id' => [
                $offer['publication']['marketplaces']['base']['id'] ?? null,
                $scope['marketplace'],
            ],
        ];
        foreach ($observedFields as $field => [$actual, $expectedValue]) {
            if ($actual !== $expectedValue) {
                throw new LocalizedException(__('The read-back does not match the exact destination at %1.', $field));
            }
        }
        if (!is_array($entries) || !array_is_list($entries) || count($entries) !== 1 || !is_array($entries[0])) {
            throw new LocalizedException(__('The read-back must contain one product in offer.productSet.'));
        }
        $expected = $preview['listing'];
        $entry = $entries[0];
        $producer = $entry['responsibleProducer'] ?? null;
        $person = $entry['responsiblePerson'] ?? null;
        $information = $entry['safetyInformation'] ?? null;
        $differences = [];
        if (($producer['id'] ?? null) !== $expected['responsible_producer_id']
            || (array_key_exists('type', (array)$producer) && ($producer['type'] ?? null) !== 'ID')
        ) {
            $differences[] = 'responsible_producer_id';
        }
        if (isset($expected['responsible_person_id'])
            ? ($person['id'] ?? null) !== $expected['responsible_person_id']
            : $person !== null
        ) {
            $differences[] = 'responsible_person_id';
        }
        if (isset($expected['safety_information'])
            ? (($information['type'] ?? null) !== 'TEXT' || ($information['description'] ?? null) !== $expected['safety_information'])
            : $information !== null
        ) {
            $differences[] = 'safety_information';
        }
        return $differences;
    }

    public function validateDestination(array $scope): void
    {
        if (!is_string($scope['store'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $scope['store'])
            || !is_string($scope['marketplace'] ?? null) || !isset(self::LOCALES[$scope['marketplace']])
            || self::LOCALES[$scope['marketplace']] !== ($scope['locale'] ?? null)
            || !in_array($scope['environment'] ?? null, ['sandbox', 'production'], true)
            || !$this->isNumericId($scope['account'] ?? null)
        ) {
            throw new LocalizedException(__('Enter a valid Allegro destination, Magento store and locale.'));
        }
    }

    public function validateSeller(array $scope, array $observation): void
    {
        $seller = $observation['seller'] ?? null;
        $fields = [
            'environment' => [$observation['environment'] ?? null, $scope['environment']],
            'seller.id' => [$seller['id'] ?? null, $scope['account']],
            'seller.baseMarketplace.id' => [$seller['baseMarketplace']['id'] ?? null, $scope['marketplace']],
        ];
        foreach ($fields as $field => [$actual, $expected]) {
            if ($actual !== $expected) {
                throw new LocalizedException(
                    __('The seller read-back does not match the exact destination at %1.', $field)
                );
            }
        }
    }

    public function isNumericId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::NUMERIC_ID, $value) === 1;
    }

    public function isContactId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    private function positiveInt(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 4294967295;
    }

    private function text(mixed $value, int $limit, bool $multiline = false): bool
    {
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > $limit
        ) {
            return false;
        }
        $text = $multiline ? str_replace(["\t", "\r", "\n"], '', $value) : $value;
        return preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 0;
    }
}
