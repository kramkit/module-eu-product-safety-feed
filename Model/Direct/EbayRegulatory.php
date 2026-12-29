<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use Magento\Framework\Exception\LocalizedException;

class EbayRegulatory
{
    private const ADDRESS = [
        'addressLine1' => 180,
        'addressLine2' => 180,
        'city' => 64,
        'postalCode' => 9,
        'stateOrProvince' => 64,
    ];
    private const CONTACT_FIELDS = [
        'companyName', 'addressLine1', 'addressLine2', 'city', 'postalCode',
        'stateOrProvince', 'country', 'email', 'contactUrl', 'phone',
    ];
    private const SAFETY_FIELDS = ['component', 'pictograms', 'statements'];

    public function expected(array $approved, array $panel): array
    {
        $expected = ['manufacturer' => $this->contact($approved, $panel, 'manufacturer')];
        if (($panel['responsible_name'] ?? '') !== '') {
            $expected['responsiblePersons'] = [$this->contact($approved, $panel, 'responsible')
                + ['types' => ['EUResponsiblePerson']]];
        } elseif (array_key_exists('ebay_responsible_address', $approved)) {
            throw new LocalizedException(__('The approved eBay responsible person must also be present in the published revision.'));
        }

        $safety = $this->productSafety($approved, $panel);
        if ($safety !== []) {
            $expected['productSafety'] = $safety;
        }
        return $expected;
    }

    public function differences(array $expected, mixed $observed, array $panel): array
    {
        $differences = [];
        if (!is_array($observed) || ($observed !== [] && array_is_list($observed))) {
            $differences[] = 'regulatory';
            $observed = [];
        }
        $this->compareFields(
            $differences,
            'regulatory.manufacturer',
            self::CONTACT_FIELDS,
            $expected['manufacturer'],
            $observed['manufacturer'] ?? null
        );

        $people = $observed['responsiblePersons'] ?? [];
        $expectedPeople = $expected['responsiblePersons'] ?? [];
        if (!is_array($people) || !array_is_list($people) || count($people) !== count($expectedPeople)) {
            $differences[] = 'regulatory.responsiblePersons';
        } elseif ($expectedPeople !== []) {
            $this->compareFields(
                $differences,
                'regulatory.responsiblePersons[0]',
                [...self::CONTACT_FIELDS, 'types'],
                $expectedPeople[0],
                $people[0]
            );
        }

        $safety = $expected['productSafety'] ?? [];
        $this->compareFields(
            $differences,
            'regulatory.productSafety',
            self::SAFETY_FIELDS,
            $safety,
            $observed['productSafety'] ?? null
        );
        if (($panel['warnings'] ?? '') !== '' && !isset($safety['component']) && !isset($safety['statements'])
        ) {
            $differences[] = 'regulatory.productSafety.warningsUnmapped';
        }
        if (($panel['pictogram'] ?? '') !== '' && !isset($safety['pictograms'])) {
            $differences[] = 'regulatory.productSafety.pictogramUnmapped';
        }
        if (($panel['document_refs'] ?? '') !== '' || ($panel['documents'] ?? []) !== []
            || ($observed['documents'] ?? []) !== []
        ) {
            $differences[] = 'regulatory.documents.unverified';
        }
        return $differences;
    }

    private function contact(array $approved, array $panel, string $role): array
    {
        $mapping = $approved['ebay_' . $role . '_address'] ?? null;
        $publishedAddress = $panel[$role . '_address'] ?? null;
        $name = $panel[$role . '_name'] ?? null;
        $email = $panel[$role . '_email'] ?? null;
        $country = $panel[$role . '_country'] ?? null;
        if (!is_array($mapping) || !is_string($publishedAddress) || trim($publishedAddress) === ''
            || ($mapping['published_address'] ?? null) !== $publishedAddress
            || !$this->isText($name, 100) || !$this->isText($email, 180)
            || !is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1
        ) {
            throw new LocalizedException(__('Review the eBay %1 fields against the published contact.', $role));
        }
        $this->requireKeys($mapping, ['published_address', ...array_keys(self::ADDRESS)], 'address');
        $address = [];
        foreach (self::ADDRESS as $field => $limit) {
            if (!array_key_exists($field, $mapping) && in_array($field, ['addressLine2', 'stateOrProvince'], true)) {
                continue;
            }
            if (!$this->isText($mapping[$field] ?? null, $limit)) {
                throw new LocalizedException(__('Provide a valid eBay %1 address at %2.', $role, $field));
            }
            $address[$field] = $mapping[$field];
        }
        return ['companyName' => $name, 'country' => $country, 'email' => $email] + $address;
    }

    private function productSafety(array $approved, array $panel): array
    {
        if (!array_key_exists('ebay_product_safety', $approved)) {
            return [];
        }
        $mapping = $approved['ebay_product_safety'];
        $warnings = $panel['warnings'] ?? '';
        $pictogram = $panel['pictogram'] ?? '';
        if (!is_array($mapping) || ($mapping['published_warnings'] ?? null) !== $warnings
            || ($mapping['published_pictogram'] ?? null) !== $pictogram
        ) {
            throw new LocalizedException(__('Review the eBay safety labels against the published warnings and pictogram.'));
        }
        $this->requireKeys($mapping, [...self::SAFETY_FIELDS, 'published_warnings', 'published_pictogram'], 'productSafety');
        $statements = $this->codes($mapping['statements'] ?? [], 'statements', 'EBPSS', 8);
        $pictograms = $this->codes($mapping['pictograms'] ?? [], 'pictograms', 'EBPSP', 2);
        $component = $mapping['component'] ?? null;
        if (($warnings === '' && $statements !== []) || ($pictogram === '' && $pictograms !== [])
            || ($component !== null && (!$this->isText($component, 120) || $component !== $warnings
                || ($pictograms === [] && $statements === [])))
        ) {
            throw new LocalizedException(__('The eBay safety fields must represent the published warnings and pictogram.'));
        }
        return array_filter(
            compact('component', 'pictograms', 'statements'),
            static fn(mixed $value): bool => $value !== [] && $value !== null
        );
    }

    private function codes(mixed $codes, string $field, string $prefix, int $limit): array
    {
        if (!is_array($codes) || !array_is_list($codes) || count($codes) > $limit) {
            throw new LocalizedException(__('Provide a list of approved eBay safety codes at %1.', $field));
        }
        foreach ($codes as $code) {
            if (!is_string($code) || preg_match('/^' . $prefix . '[0-9]{3,8}$/D', $code) !== 1) {
                throw new LocalizedException(__('Provide a valid eBay safety code at %1.', $field));
            }
        }
        if (count(array_unique($codes)) !== count($codes)) {
            throw new LocalizedException(__('Remove duplicate eBay safety codes at %1.', $field));
        }
        return $codes;
    }

    private function compareFields(array &$differences, string $path, array $fields, array $expected, mixed $observed): void
    {
        $observed ??= [];
        if (!is_array($observed) || ($observed !== [] && array_is_list($observed))) {
            $differences[] = $path;
            return;
        }
        foreach ($fields as $field) {
            $wanted = $expected[$field] ?? null;
            $actual = $observed[$field] ?? null;
            if (in_array($field, ['pictograms', 'statements', 'types'], true)) {
                $wanted = $this->orderedStrings($wanted ?? []);
                $actual = $this->orderedStrings($actual ?? []);
            } elseif ($actual === '') {
                $actual = null;
            }
            if ($actual !== $wanted) {
                $differences[] = $path . '.' . $field;
            }
        }
        if (array_diff(array_keys($observed), $fields) !== []) {
            $differences[] = $path . '.unrecognizedFields';
        }
    }

    private function orderedStrings(mixed $values): ?array
    {
        if (!is_array($values) || !array_is_list($values)) {
            return null;
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                return null;
            }
        }
        sort($values, SORT_STRING);
        return $values;
    }

    private function requireKeys(array $mapping, array $allowed, string $section): void
    {
        if (array_diff(array_keys($mapping), $allowed) !== []) {
            throw new LocalizedException(__('Remove unsupported eBay mapping fields from %1.', $section));
        }
    }

    private function isText(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && trim($value) === $value
            && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $limit
            && preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) === 0;
    }
}
