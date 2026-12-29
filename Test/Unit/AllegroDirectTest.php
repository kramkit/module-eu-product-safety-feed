<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Test\Unit;

use KramKit\EuProductSafetyFeed\Model\Allegro;
use KramKit\EuProductSafetyFeed\Model\Direct\AllegroChannel;
use KramKit\EuProductSafetyFeed\Model\Direct\Gateway;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AllegroDirectTest extends TestCase
{
    private const TARGET = [
        'store' => 'polish',
        'locale' => 'pl_PL',
        'environment' => 'sandbox',
        'account' => '1001',
        'marketplace' => 'allegro-pl',
        'sku' => 'FRAME-01',
        'offer_id' => '100001',
    ];
    private const PRODUCER = '11111111-2222-4333-a444-555555555555';
    private const PERSON = '22222222-3333-4444-a555-666666666666';
    private const PRODUCT = '33333333-4444-4555-a666-777777777777';
    private const COMMAND = '44444444-5555-4666-a777-888888888888';
    private const WARNING = "Chronić przed ogniem.\nNie używać po uszkodzeniu.";
    private const PANEL = [
        'manufacturer_name' => 'Example Producer',
        'responsible_name' => 'Example Distributor',
        'warnings' => self::WARNING,
    ];

    public function testSendsOnlyDifferingFieldsToAnExactOfferAndVerifiesReadBack(): void
    {
        $offer = $this->offer();
        $offer['productSet'][0]['responsiblePerson'] = null;
        $offer['productSet'][0]['safetyInformation'] = ['type' => 'NO_SAFETY_INFORMATION'];
        $change = [
            'responsiblePerson' => ['id' => self::PERSON],
            'safetyInformation' => ['type' => 'TEXT', 'description' => self::WARNING],
        ];
        $gateway = $this->gateway($offer);
        $gateway->expects(self::once())->method('put')->with('/sale/offer-modification-commands/' . self::COMMAND, [
            'modification' => $change,
            'offerCriteria' => [['offers' => [['id' => '100001']], 'type' => 'CONTAINS_OFFERS']],
        ]);
        $channel = new AllegroChannel(new Allegro());
        $plan = $channel->inspect($gateway, self::TARGET, $this->mapping(), self::PANEL);
        self::assertSame(['responsible_person_id', 'safety_information'], $plan['differences']);
        self::assertSame(self::PRODUCT, $plan['identity']['product_id']);
        self::assertSame($change, $plan['change']);
        self::assertSame($change, $plan['suggestion']);
        $channel->send($gateway, self::TARGET + ['command_id' => self::COMMAND], $plan['change']);

        $readBack = $channel->inspect($this->gateway($this->offer()), self::TARGET, $this->mapping(), self::PANEL);
        self::assertSame([], $readBack['differences']);
        self::assertNull($readBack['change']);
        self::assertSame($plan['identity'], $readBack['identity']);
        self::assertNotSame($plan['before'], $readBack['before']);
    }

    public function testSellerMismatchStopsBeforeAnyOfferOrContactRead(): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects(self::once())->method('get')->with('/me')->willReturn([
            'id' => '1002',
            'baseMarketplace' => ['id' => 'allegro-pl'],
        ]);
        $gateway->expects(self::never())->method('put');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('seller.id');
        (new AllegroChannel(new Allegro()))->inspect($gateway, self::TARGET, $this->mapping(), self::PANEL);
    }

    public function testApprovedContactMustBeReturnedWithTheExactId(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('approved contact ID');
        (new AllegroChannel(new Allegro()))->inspect(
            $this->gateway($this->offer(), true, ['id' => self::PERSON]),
            self::TARGET,
            $this->mapping(),
            self::PANEL
        );
    }

    public function testBundleCannotBePlanned(): void
    {
        $offer = $this->offer();
        $offer['productSet'][] = ['product' => ['id' => self::PERSON]];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('one product');
        (new AllegroChannel(new Allegro()))->inspect(
            $this->gateway($offer),
            self::TARGET,
            $this->mapping(),
            self::PANEL
        );
    }

    #[DataProvider('unwritableSafetyStates')]
    public function testUnsupportedEvidenceCannotBeOverwritten(array $entry, array $panel, string $reason): void
    {
        $offer = $this->offer();
        $offer['productSet'][0] = $entry + $offer['productSet'][0];
        $result = (new AllegroChannel(new Allegro()))->inspect(
            $this->gateway($offer),
            self::TARGET,
            $this->mapping(),
            $panel + self::PANEL
        );
        self::assertSame($reason, $result['reason']);
        self::assertNull($result['change']);
        self::assertArrayNotHasKey('suggestion', $result);
    }

    public static function unwritableSafetyStates(): array
    {
        return [
            'attachments' => [
                ['safetyInformation' => ['type' => 'ATTACHMENTS', 'attachments' => [['id' => self::PERSON]]]],
                [],
                'unsupported_existing_safety_information',
            ],
            'unknown data alongside matching text' => [
                ['safetyInformation' => ['type' => 'TEXT', 'description' => self::WARNING, 'extra' => true]],
                [],
                'unsupported_existing_safety_information',
            ],
            'documents in pinned publication' => [[], ['document_refs' => '19'], 'published_safety_documents'],
            'exemption' => [['marketedBeforeGPSRObligation' => true], [], 'unsupported_gpsr_exemption'],
            'missing text' => [[], ['warnings' => ''], 'published_safety_text_required'],
            'HTML' => [[], ['warnings' => '<p>Use protective gloves.</p>'], 'unsupported_published_safety_text'],
        ];
    }

    public function testDoesNotRemoveExistingResponsiblePersonWhenApprovalOmitsTheRole(): void
    {
        $result = (new AllegroChannel(new Allegro()))->inspect(
            $this->gateway($this->offer(), false),
            self::TARGET,
            $this->mapping(false),
            ['responsible_name' => ''] + self::PANEL
        );
        self::assertSame(['responsible_person_id'], $result['differences']);
        self::assertSame('existing_responsible_person_requires_review', $result['reason']);
        self::assertNull($result['change']);
    }

    public function testOffersWithAnAdditionalMarketplaceCannotBePlanned(): void
    {
        $offer = $this->offer();
        $offer['publication']['marketplaces']['additional'] = [['id' => 'allegro-cz']];
        $result = (new AllegroChannel(new Allegro()))->inspect(
            $this->gateway($offer),
            self::TARGET,
            $this->mapping(),
            self::PANEL
        );
        self::assertSame('additional_marketplaces', $result['reason']);
        self::assertNull($result['change']);
    }

    public function testRejectsWriteFieldsOutsideTheSafetyAllowlist(): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects(self::never())->method('put');
        $this->expectException(LocalizedException::class);
        (new AllegroChannel(new Allegro()))->send(
            $gateway,
            self::TARGET + ['command_id' => self::COMMAND],
            ['productSet' => [['product' => ['id' => self::PRODUCT]]]]
        );
    }

    public function testContactEditsChangeThePlanPinWithoutExposingContactData(): void
    {
        $channel = new AllegroChannel(new Allegro());
        $first = $channel->inspect($this->gateway($this->offer()), self::TARGET, $this->mapping(), self::PANEL);
        $changed = $channel->inspect(
            $this->gateway($this->offer(), true, ['id' => self::PRODUCER, 'name' => 'Updated contact']),
            self::TARGET,
            $this->mapping(),
            self::PANEL
        );
        self::assertNotSame($first['identity']['producer_record'], $changed['identity']['producer_record']);
        self::assertStringNotContainsString('Updated contact', json_encode($changed, JSON_THROW_ON_ERROR));
    }

    private function gateway(array $offer, bool $withPerson = true, array $producer = []): Gateway
    {
        $responses = [
            '/me' => ['id' => '1001', 'baseMarketplace' => ['id' => 'allegro-pl']],
            '/sale/product-offers/100001' => $offer,
            '/sale/responsible-producers/' . self::PRODUCER => $producer + ['id' => self::PRODUCER],
        ];
        if ($withPerson) {
            $responses['/sale/responsible-persons/' . self::PERSON] = ['id' => self::PERSON];
        }
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects(self::atLeastOnce())->method('get')->willReturnCallback(
            static function (string $path) use ($responses): array {
                self::assertArrayHasKey($path, $responses);
                return $responses[$path];
            }
        );
        return $gateway;
    }

    private function mapping(bool $withPerson = true): array
    {
        $mapping = self::TARGET + [
            'profile_id' => 2,
            'revision' => 4,
            'approval_reference' => 'Catalog safety review 278',
            'text_only_reviewed' => true,
            'responsible_producer_id' => self::PRODUCER,
        ];
        return $withPerson ? $mapping + ['responsible_person_id' => self::PERSON] : $mapping;
    }

    private function offer(): array
    {
        return [
            'id' => '100001',
            'external' => ['id' => 'FRAME-01'],
            'language' => 'pl-PL',
            'productSet' => [[
                'product' => ['id' => self::PRODUCT, 'parameters' => [['id' => '1', 'values' => ['A']]]],
                'quantity' => ['value' => 1],
                'marketedBeforeGPSRObligation' => false,
                'responsibleProducer' => ['id' => self::PRODUCER],
                'responsiblePerson' => ['id' => self::PERSON],
                'safetyInformation' => ['type' => 'TEXT', 'description' => self::WARNING],
            ]],
            'publication' => ['status' => 'INACTIVE', 'marketplaces' => ['base' => ['id' => 'allegro-pl']]],
            'stock' => ['available' => 50],
            'description' => ['sections' => [['items' => [['type' => 'TEXT', 'content' => '<p>A frame.</p>']]]]],
        ];
    }
}
