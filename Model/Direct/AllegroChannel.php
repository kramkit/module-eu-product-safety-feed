<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use KramKit\EuProductSafetyFeed\Model\Allegro;
use Magento\Framework\Exception\LocalizedException;

class AllegroChannel implements ChannelInterface
{
    private const FIELDS = [
        'responsible_producer_id' => 'responsibleProducer',
        'responsible_person_id' => 'responsiblePerson',
        'safety_information' => 'safetyInformation',
    ];
    private const DOCUMENTED_INFORMATION = ['type' => true, 'description' => true, 'attachments' => true];
    private const COMMAND_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    public function __construct(private readonly Allegro $allegro)
    {
    }

    public function inspect(Gateway $api, array $target, array $approved, array $panel): array
    {
        $mapping = $this->allegro->mapping($target, $approved);
        $offerId = $target['offer_id'] ?? null;
        if (!$this->allegro->isNumericId($offerId) || ($approved['offer_id'] ?? null) !== $offerId) {
            throw new LocalizedException(__('Provide the exact approved Allegro offer ID.'));
        }

        $listing = $this->allegro->listing($mapping, $panel);
        $seller = $api->get('/me');
        $observation = ['environment' => $mapping['environment'], 'seller' => $seller];
        $this->allegro->validateSeller($mapping, $observation);
        $offer = $api->get('/sale/product-offers/' . $offerId);
        $observation['offer'] = $offer;
        $differences = $this->allegro->differences(
            ['scope' => $mapping, 'listing' => $listing],
            $observation,
            $offerId
        );

        $entry = $offer['productSet'][0];
        $productId = $entry['product']['id'] ?? null;
        if (!$this->allegro->isContactId($productId)) {
            throw new LocalizedException(__('The Allegro offer must contain one identifiable catalog product.'));
        }
        $producer = $this->contactFingerprint(
            $api,
            '/sale/responsible-producers/',
            $mapping['responsible_producer_id']
        );
        $person = $mapping['responsible_person_id'] === null ? null
            : $this->contactFingerprint($api, '/sale/responsible-persons/', $mapping['responsible_person_id']);
        $identity = [
            'offer_id' => $offerId,
            'product_id' => $productId,
            'producer_record' => $producer,
            'person_record' => $person,
            'marketed_before_gpsr_obligation' => $entry['marketedBeforeGPSRObligation'] ?? null,
            'publication_status' => $offer['publication']['status'] ?? null,
        ];
        $before = $identity + [
            'responsible_producer' => $this->fingerprint($entry['responsibleProducer'] ?? null),
            'responsible_person' => $this->fingerprint($entry['responsiblePerson'] ?? null),
            'safety_information' => $this->fingerprint($entry['safetyInformation'] ?? null),
        ];
        $result = ['differences' => $differences, 'before' => $before, 'identity' => $identity, 'change' => null];
        $reason = $this->unsupportedReason($offer, $entry, $listing, $panel);
        if ($reason !== null) {
            return $result + ['reason' => $reason];
        }
        if ($differences === []) {
            return $result;
        }

        $change = [];
        foreach ($differences as $field) {
            $change[self::FIELDS[$field]] = $field === 'safety_information'
                ? ['type' => 'TEXT', 'description' => $listing[$field]]
                : ['id' => $listing[$field]];
        }
        $result['change'] = $change;
        return $result + ['suggestion' => $change];
    }

    public function send(Gateway $api, array $target, array $change): void
    {
        $offerId = $target['offer_id'] ?? null;
        $commandId = $target['command_id'] ?? null;
        if (!$this->allegro->isNumericId($offerId) || !is_string($commandId)
            || preg_match(self::COMMAND_ID, $commandId) !== 1 || $change === []
        ) {
            throw new LocalizedException(__('The Allegro change requires an exact offer and command ID.'));
        }
        foreach ($change as $field => $value) {
            $this->validateField($field, $value);
        }

        // A product-offer PATCH replaces productSet and can refresh unrelated catalog content.
        // The command endpoint accepts the GPSR fields independently and targets one exact offer.
        $api->put('/sale/offer-modification-commands/' . $commandId, [
            'modification' => $change,
            'offerCriteria' => [['offers' => [['id' => $offerId]], 'type' => 'CONTAINS_OFFERS']],
        ]);
    }

    private function unsupportedReason(array $offer, array $entry, array $listing, array $panel): ?string
    {
        if (!in_array($offer['publication']['status'] ?? null, ['ACTIVE', 'INACTIVE'], true)) {
            return 'unsupported_offer_status';
        }
        if (($offer['publication']['marketplaces']['additional'] ?? []) !== []
            || ($offer['additionalMarketplaces'] ?? []) !== []
        ) {
            return 'additional_marketplaces';
        }
        if (!in_array($entry['marketedBeforeGPSRObligation'] ?? null, [null, false], true)) {
            return 'unsupported_gpsr_exemption';
        }
        if (($panel['document_refs'] ?? '') !== '') {
            return 'published_safety_documents';
        }
        if (!$this->knownSafetyInformation($entry['safetyInformation'] ?? null)) {
            return 'unsupported_existing_safety_information';
        }
        if (!$this->knownContactReference($entry['responsibleProducer'] ?? null, 'type', ['ID'])
            || !$this->knownContactReference($entry['responsiblePerson'] ?? null, 'name')
        ) {
            return 'unsupported_existing_contact_reference';
        }
        if (!isset($listing['responsible_person_id']) && isset($entry['responsiblePerson'])) {
            return 'existing_responsible_person_requires_review';
        }
        if (!isset($listing['safety_information'])) {
            return 'published_safety_text_required';
        }
        if (!$this->validSafetyText($listing['safety_information'])) {
            return 'unsupported_published_safety_text';
        }
        return null;
    }

    private function knownSafetyInformation(mixed $information): bool
    {
        if ($information === null) {
            return true;
        }
        if (!is_array($information) || array_diff_key($information, self::DOCUMENTED_INFORMATION)
            || !in_array($information['attachments'] ?? null, [null, []], true)
        ) {
            return false;
        }
        return match ($information['type'] ?? null) {
            'TEXT' => $this->validSafetyText($information['description'] ?? null),
            'NO_SAFETY_INFORMATION' => ($information['description'] ?? null) === null,
            default => false,
        };
    }

    private function knownContactReference(mixed $reference, string $optionalKey, ?array $allowedValues = null): bool
    {
        if ($reference === null) {
            return true;
        }
        if (!is_array($reference) || !$this->allegro->isContactId($reference['id'] ?? null)
            || array_diff_key($reference, ['id' => true, $optionalKey => true])
        ) {
            return false;
        }
        return !array_key_exists($optionalKey, $reference) || ($allowedValues === null
            ? is_string($reference[$optionalKey])
            : in_array($reference[$optionalKey], $allowedValues, true));
    }

    private function validateField(string|int $field, mixed $value): void
    {
        $valid = is_array($value) && match ($field) {
            'responsibleProducer', 'responsiblePerson' => count($value) === 1
                && $this->allegro->isContactId($value['id'] ?? null),
            'safetyInformation' => count($value) === 2 && ($value['type'] ?? null) === 'TEXT'
                && $this->validSafetyText($value['description'] ?? null),
            default => false,
        };
        if (!$valid) {
            throw new LocalizedException(__('The Allegro command contains an unsupported safety field.'));
        }
    }

    private function validSafetyText(mixed $value): bool
    {
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > 5000 || $value !== strip_tags($value)
        ) {
            return false;
        }
        return preg_match(
            '/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',
            str_replace("\n", '', $value)
        ) === 0;
    }

    private function contactFingerprint(Gateway $api, string $path, string $id): string
    {
        $contact = $api->get($path . $id);
        if (($contact['id'] ?? null) !== $id) {
            throw new LocalizedException(__('The approved contact ID could not be verified for the Allegro seller.'));
        }
        return $this->fingerprint($contact);
    }

    private function fingerprint(mixed $value): string
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            $value = array_map($this->fingerprint(...), $value);
        }
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
