<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Test\Unit;

use KramKit\EuProductSafetyFeed\Model\Direct\EbayChannel;
use KramKit\EuProductSafetyFeed\Model\Direct\EbayRegulatory;
use KramKit\EuProductSafetyFeed\Model\Direct\Gateway;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class EbayChannelTest extends TestCase
{
    private const TARGET = [
        'store' => 'german',
        'locale' => 'de_DE',
        'environment' => 'sandbox',
        'account' => 'seller-synthetic-01',
        'marketplace' => 'EBAY_DE',
        'sku' => 'SAFETY-FIXTURE',
        'offer_id' => '123456789',
    ];
    private const WARNING = 'Nicht für Kinder unter 3 Jahren geeignet.';
    private const PANEL = [
        'manufacturer_name' => 'Example Manufacturing',
        'manufacturer_address' => "Werkstraße 12\n8004 Zürich",
        'manufacturer_country' => 'CH',
        'manufacturer_email' => 'manufacturer@example.test',
        'responsible_name' => 'Example EU Contact',
        'responsible_address' => "Musterstraße 8\n10115 Berlin",
        'responsible_country' => 'DE',
        'responsible_email' => 'contact@example.test',
        'warnings' => self::WARNING,
        'pictogram' => 'warning',
        'document_refs' => '',
    ];

    public function testMatchingReadBackUsesTheExactOfferListingAndInventoryLocale(): void
    {
        $result = $this->channel()->inspect($this->api($this->offer()), self::TARGET, $this->mapping(), self::PANEL);

        self::assertSame([], $result['differences']);
        self::assertNull($result['change']);
        self::assertArrayNotHasKey('suggestion', $result);
        self::assertSame('234567890', $result['before']['listingId']);
        self::assertSame('de_DE', $result['before']['inventoryLocale']);
    }

    public function testReportsFieldPathsAndUsesOnlyApprovedValuesInTheFragment(): void
    {
        $offer = $this->offer();
        $offer['regulatory']['manufacturer']['city'] = 'Unapproved City';
        $offer['regulatory']['manufacturer']['contactUrl'] = 'https://unapproved.example/contact';
        $offer['regulatory']['responsiblePersons'][0]['types'] = [];
        $offer['regulatory']['productSafety']['statements'] = ['EBPSS105'];
        unset($offer['regulatory']['manufacturer']['email']);

        $result = $this->channel()->inspect($this->api($offer), self::TARGET, $this->mapping(), self::PANEL);

        self::assertSame([
            'regulatory.manufacturer.city',
            'regulatory.manufacturer.email',
            'regulatory.manufacturer.contactUrl',
            'regulatory.responsiblePersons[0].types',
            'regulatory.productSafety.statements',
        ], $result['differences']);
        self::assertNull($result['change']);
        self::assertSame('Zürich', $result['suggestion']['regulatory']['manufacturer']['city']);
        self::assertSame(['EBPSS101'], $result['suggestion']['regulatory']['productSafety']['statements']);
        self::assertStringNotContainsString('Unapproved City', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('unapproved.example', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testMissingRegulatoryFieldsAndUnmappedContentCannotMatch(): void
    {
        $offer = $this->offer();
        unset($offer['regulatory']);
        $mapping = $this->mapping();
        unset($mapping['ebay_product_safety']);
        $panel = array_replace(self::PANEL, ['document_refs' => 'approved-manual']);
        $result = $this->channel()->inspect($this->api($offer), self::TARGET, $mapping, $panel);

        self::assertContains('regulatory.manufacturer.companyName', $result['differences']);
        self::assertContains('regulatory.responsiblePersons', $result['differences']);
        self::assertContains('regulatory.productSafety.warningsUnmapped', $result['differences']);
        self::assertContains('regulatory.productSafety.pictogramUnmapped', $result['differences']);
        self::assertContains('regulatory.documents.unverified', $result['differences']);
        self::assertArrayNotHasKey('productSafety', $result['suggestion']['regulatory']);
    }

    public function testAnUnexpectedDocumentAndAnExtraResponsiblePersonPreventAMatch(): void
    {
        $offer = $this->offer();
        $offer['regulatory']['documents'] = [['documentId' => 'unverified-document']];
        $offer['regulatory']['responsiblePersons'][] = $offer['regulatory']['responsiblePersons'][0];
        $result = $this->channel()->inspect($this->api($offer), self::TARGET, $this->mapping(), self::PANEL);

        self::assertSame(['regulatory.responsiblePersons', 'regulatory.documents.unverified'], $result['differences']);
        self::assertArrayNotHasKey('documents', $result['suggestion']['regulatory']);
    }

    public function testIdentityMismatchStopsBeforeOfferLookup(): void
    {
        $api = $this->createMock(Gateway::class);
        $api->expects(self::once())->method('get')->with('/commerce/identity/v1/user')
            ->willReturn(['userId' => 'a-different-user', 'username' => self::TARGET['account']]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('identity.userId');
        $this->channel()->inspect($api, self::TARGET, $this->mapping(), self::PANEL);
    }

    public function testRepublishedOfferWithDifferentListingIdIsRejected(): void
    {
        $offer = $this->offer();
        $offer['listing']['listingId'] = '999999999';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('offer.listing.listingId');
        $this->channel()->inspect($this->api($offer, [], 2), self::TARGET, $this->mapping(), self::PANEL);
    }

    public function testOfferScopeMustMatchEvenWhenItsGpsrFieldsMatch(): void
    {
        foreach ([
            'offerId' => '987654321',
            'marketplaceId' => 'EBAY_FR',
            'sku' => 'safety-fixture',
            'status' => 'UNPUBLISHED',
        ] as $field => $different) {
            $offer = array_replace($this->offer(), [$field => $different]);
            try {
                $this->channel()->inspect($this->api($offer, [], 2), self::TARGET, $this->mapping(), self::PANEL);
                self::fail('Accepted an incorrect eBay ' . $field . '.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('offer.' . $field, $error->getMessage());
            }
        }
    }

    public function testAnActiveListingAndStoredLocaleAreRequired(): void
    {
        $offer = $this->offer();
        $offer['listing']['listingStatus'] = 'ENDED';
        try {
            $this->channel()->inspect($this->api($offer, [], 2), self::TARGET, $this->mapping(), self::PANEL);
            self::fail('Accepted an inactive eBay listing.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('offer.listing.listingStatus', $error->getMessage());
        }

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('inventoryItem.locale');
        $this->channel()->inspect(
            $this->api($this->offer(), ['sku' => self::TARGET['sku'], 'locale' => 'en_GB']),
            self::TARGET,
            $this->mapping(),
            self::PANEL
        );
    }

    public function testUnapprovedProductSafetyStructureCannotMatch(): void
    {
        $offer = $this->offer();
        $offer['regulatory']['productSafety'] = [
            'component' => self::WARNING,
            'statements' => ['EBPSS101', 'EBPSS101'],
            'pictograms' => ['not-a-list' => 'EBPSP101'],
            'unrecognized-remote-field' => 'unapproved value',
        ];
        $result = $this->channel()->inspect($this->api($offer), self::TARGET, $this->mapping(), self::PANEL);

        self::assertSame([
            'regulatory.productSafety.pictograms',
            'regulatory.productSafety.statements',
            'regulatory.productSafety.unrecognizedFields',
        ], $result['differences']);
    }

    public function testSafetyMappingMustReferToThePublishedWarning(): void
    {
        $mapping = $this->mapping();
        $mapping['ebay_product_safety']['published_warnings'] = 'Another warning';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('published warnings and pictogram');
        $this->channel()->inspect($this->api($this->offer(), [], 0), self::TARGET, $mapping, self::PANEL);
    }

    public function testAnAttemptToSendMakesNoGatewayRequests(): void
    {
        $api = $this->createMock(Gateway::class);
        $api->expects(self::never())->method('get');
        $api->expects(self::never())->method('put');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Direct GPSR submission is unavailable');
        $this->channel()->send($api, self::TARGET, ['regulatory' => []]);
    }

    private function channel(): EbayChannel
    {
        return new EbayChannel(new EbayRegulatory());
    }

    private function api(array $offer, ?array $item = null, int $requests = 3): Gateway
    {
        $headers = ['Accept-Language' => 'de-DE'];
        $api = $this->createMock(Gateway::class);
        $api->expects(self::exactly($requests))->method('get')->willReturnMap([
            ['/commerce/identity/v1/user', [], [], ['userId' => self::TARGET['account']]],
            ['/sell/inventory/v1/offer/123456789', [], $headers, $offer],
            ['/sell/inventory/v1/inventory_item/SAFETY-FIXTURE', [], $headers, $item ?? [
                'sku' => self::TARGET['sku'],
                'locale' => 'de_DE',
            ]],
        ]);
        return $api;
    }

    private function mapping(): array
    {
        return self::TARGET + [
            'profile_id' => 2,
            'revision' => 4,
            'approval_reference' => 'merchant-review-482',
            'ebay_listing_id' => '234567890',
            'ebay_manufacturer_address' => [
                'published_address' => self::PANEL['manufacturer_address'],
                'addressLine1' => 'Werkstraße 12',
                'city' => 'Zürich',
                'postalCode' => '8004',
            ],
            'ebay_responsible_address' => [
                'published_address' => self::PANEL['responsible_address'],
                'addressLine1' => 'Musterstraße 8',
                'city' => 'Berlin',
                'postalCode' => '10115',
            ],
            'ebay_product_safety' => [
                'published_warnings' => self::WARNING,
                'published_pictogram' => 'warning',
                'pictograms' => ['EBPSP101'],
                'statements' => ['EBPSS101'],
                'component' => self::WARNING,
            ],
        ];
    }

    private function offer(): array
    {
        return [
            'offerId' => '123456789',
            'marketplaceId' => 'EBAY_DE',
            'sku' => self::TARGET['sku'],
            'status' => 'PUBLISHED',
            'listing' => ['listingId' => '234567890', 'listingStatus' => 'ACTIVE'],
            'regulatory' => [
                'manufacturer' => [
                    'companyName' => 'Example Manufacturing',
                    'addressLine1' => 'Werkstraße 12',
                    'city' => 'Zürich',
                    'postalCode' => '8004',
                    'country' => 'CH',
                    'email' => 'manufacturer@example.test',
                ],
                'responsiblePersons' => [[
                    'companyName' => 'Example EU Contact',
                    'addressLine1' => 'Musterstraße 8',
                    'city' => 'Berlin',
                    'postalCode' => '10115',
                    'country' => 'DE',
                    'email' => 'contact@example.test',
                    'types' => ['EUResponsiblePerson'],
                ]],
                'productSafety' => [
                    'component' => self::WARNING,
                    'pictograms' => ['EBPSP101'],
                    'statements' => ['EBPSS101'],
                ],
            ],
        ];
    }
}
