<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Scope;
use KramKit\EuProductSafetyFeed\Console\Feed;
use KramKit\EuProductSafetyFeed\Model\Adapter;
use KramKit\EuProductSafetyFeed\Model\Allegro;
use KramKit\EuProductSafetyFeed\Model\Batch;
use KramKit\ProductFeed\Model\Listing\Allegro as Listing;
use KramKit\ProductFeed\Model\Marketplace\Allegro as Marketplace;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class AdapterTest extends TestCase
{
    private const TARGET = [
        'store' => 'polish',
        'locale' => 'pl_PL',
        'environment' => 'sandbox',
        'account' => '1001',
        'marketplace' => 'allegro-pl',
        'sku' => 'FRAME-01',
    ];
    private const PRODUCER = '11111111-2222-4333-a444-555555555555';
    private const PERSON = '22222222-3333-4444-a555-666666666666';
    private const WARNING = 'Chronić przed ogniem.';

    public function testPreviewUsesOnlyApprovedSellerIdsAndPublishedText(): void
    {
        $actual = $this->adapter()->preview(self::TARGET, $this->mapping());
        self::assertSame([
            'scope' => self::TARGET,
            'profile_id' => 2,
            'revision' => 4,
            'listing' => [
                'responsible_producer_id' => self::PRODUCER,
                'responsible_person_id' => self::PERSON,
                'safety_information' => self::WARNING,
            ],
        ], $actual);
    }

    public function testComparesTheRawProductSetAndReportsOnlyFieldNames(): void
    {
        $adapter = $this->adapter();
        $readBack = $this->observation();
        self::assertSame('matched', $adapter->compare(self::TARGET, $this->mapping(), $readBack, '100001')['status']);
        $readBack['offer']['productSet'][0]['responsiblePerson']['id'] = self::PRODUCER;
        $readBack['offer']['productSet'][0]['safetyInformation']['description'] = 'Changed text';
        $result = $adapter->compare(self::TARGET, $this->mapping(), $readBack, '100001');
        self::assertSame('different', $result['status']);
        self::assertSame(['responsible_person_id', 'safety_information'], $result['differences']);
        self::assertArrayNotHasKey('listing', $result);
    }

    public function testReadsProducerIdInTheOfferResponseAndRejectsNameBasedReference(): void
    {
        $readBack = $this->observation();
        unset($readBack['offer']['productSet'][0]['responsibleProducer']['type']);
        $adapter = $this->adapter();
        self::assertSame('matched', $adapter->compare(self::TARGET, $this->mapping(), $readBack, '100001')['status']);

        $readBack['offer']['productSet'][0]['responsibleProducer']['type'] = 'NAME';
        self::assertSame(
            ['responsible_producer_id'],
            $adapter->compare(self::TARGET, $this->mapping(), $readBack, '100001')['differences']
        );
    }

    public function testBatchWritesMatchesDifferencesAndFailuresAndReturnsBlockedExitCode(): void
    {
        $different = $this->batchRow('100002');
        $different['offer']['productSet'][0]['safetyInformation']['description'] = 'Another warning';
        $wrongLanguage = $this->batchRow('100003');
        $wrongLanguage['offer']['language'] = 'cs-CZ';
        $missingPerson = $this->batchRow('100004');
        $missingPerson['mapping']['responsible_person_id'] = self::PRODUCER;
        $wrongMapping = $this->batchRow('100005');
        $wrongMapping['mapping']['account'] = '1002';
        $wrongSet = $this->batchRow('100006');
        $wrongSet['offer']['productSet'] = (object)$wrongSet['offer']['productSet'];

        [$exit, $rows] = $this->runBatch([
            $this->batchHeader(),
            $this->batchRow('100001'),
            $different,
            $wrongLanguage,
            $missingPerson,
            $wrongMapping,
            $wrongSet,
            'invalid JSON',
            $this->batchRow('100001'),
            $this->batchRow('100007'),
        ]);

        self::assertSame(2, $exit);
        self::assertSame(
            ['matched', 'different', 'blocked', 'blocked', 'blocked', 'blocked', 'blocked', 'blocked', 'matched', 'blocked'],
            array_column($rows, 'status')
        );
        self::assertSame(['safety_information'], $rows[1]['differences']);
        self::assertStringContainsString('offer.language', $rows[2]['error']);
        self::assertStringContainsString('captured seller person pages', $rows[3]['error']);
        self::assertStringContainsString('requested account', $rows[4]['error']);
        self::assertStringContainsString('offer.productSet array', $rows[5]['error']);
        self::assertSame(8, $rows[6]['line']);
        self::assertStringContainsString('first appeared on line 2', $rows[7]['error']);
        self::assertSame([
            'type' => 'summary',
            'status' => 'blocked',
            'counts' => ['matched' => 2, 'different' => 1, 'blocked' => 6],
        ], $rows[9]);
        $report = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::PRODUCER, $report);
        self::assertStringNotContainsString('Another warning', $report);
        self::assertStringNotContainsString('private@example.test', $report);
    }

    public function testBatchRejectsNumericSellerIdentityAndInvalidContactPaginationBeforeAnyOffer(): void
    {
        $header = $this->batchHeader();
        $header['seller']['id'] = 1001;
        [$exit, $rows] = $this->runBatch([$header, $this->batchRow('100001')]);
        self::assertSame(2, $exit);
        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]['line']);
        self::assertStringContainsString('seller.id', $rows[0]['error']);

        $header = $this->batchHeader();
        $header['responsible_producers'][] = $header['responsible_producers'][0];
        [$exit, $rows] = $this->runBatch([$header, $this->batchRow('100001')]);
        self::assertSame(2, $exit);
        self::assertCount(1, $rows);
        self::assertStringContainsString('repeated seller contact ID', $rows[0]['error']);

        $header = $this->batchHeader();
        $header['responsible_persons'][0]['count'] = '1';
        [$exit, $rows] = $this->runBatch([$header, $this->batchRow('100001')]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('invalid list or pagination metadata', $rows[0]['error']);
    }

    public function testBatchReturnsSuccessOrDifferenceWithoutBlockedRows(): void
    {
        $row = $this->batchRow('100001');
        [$exit, $rows] = $this->runBatch([$this->batchHeader(), $row]);
        self::assertSame(0, $exit);
        self::assertSame('matched', $rows[1]['status']);
        $row['offer']['productSet'][0]['responsibleProducer']['id'] = self::PERSON;
        [$exit, $rows] = $this->runBatch([$this->batchHeader(), $row]);
        self::assertSame(1, $exit);
        self::assertSame('different', $rows[1]['status']);
        self::assertSame(['responsible_producer_id'], $rows[0]['differences']);
    }

    public function testBatchKeepsEarlierResultsWhenALaterRecordExceedsTheLimit(): void
    {
        [$exit, $rows] = $this->runBatch([
            $this->batchHeader(),
            $this->batchRow('100001'),
            str_repeat(' ', 5 * 1024 * 1024 + 1),
            $this->batchRow('100002'),
        ]);
        self::assertSame(2, $exit);
        self::assertCount(2, $rows);
        self::assertSame('matched', $rows[0]['status']);
        self::assertSame(3, $rows[1]['line']);
        self::assertStringContainsString('5 MiB limit', $rows[1]['error']);
        self::assertSame(['matched' => 1, 'different' => 0, 'blocked' => 0], $rows[1]['counts']);
    }

    public function testBatchChecksEachPinnedMagentoRevisionAndRejectsAnEmptyBatch(): void
    {
        [$exit, $rows] = $this->runBatch([$this->batchHeader(), $this->batchRow('100001')], 5);
        self::assertSame(2, $exit);
        self::assertStringContainsString('not currently published', $rows[0]['error']);

        [$exit, $rows] = $this->runBatch([$this->batchHeader()]);
        self::assertSame(2, $exit);
        self::assertCount(1, $rows);
        self::assertStringContainsString('at least one offer row', $rows[0]['error']);
    }

    public function testBatchStopsAtTheOfferRowLimit(): void
    {
        $input = [$this->batchHeader(), ...array_fill(0, 1001, $this->batchRow('100001'))];
        [$exit, $rows] = $this->runBatch($input);
        self::assertSame(2, $exit);
        self::assertCount(1001, $rows);
        self::assertSame(1002, $rows[1000]['line']);
        self::assertStringContainsString('1000 offer rows', $rows[1000]['error']);
        self::assertSame(['matched' => 1, 'different' => 0, 'blocked' => 999], $rows[1000]['counts']);
    }

    public function testCannotApplyAnApprovalFromTheWrongAccount(): void
    {
        $mapping = $this->mapping();
        $mapping['account'] = '1002';
        $this->expectExceptionMessage('does not match the requested account');
        $this->adapter()->preview(self::TARGET, $mapping);
    }

    public function testRejectsOutdatedPublication(): void
    {
        $this->expectExceptionMessage('not currently published');
        $this->adapter('pl_PL', 5)->preview(self::TARGET, $this->mapping());
    }

    public function testRejectsMagentoLocaleDrift(): void
    {
        $this->expectExceptionMessage('active Magento store view and locale');
        $this->adapter('en_US')->preview(self::TARGET, $this->mapping());
    }

    public function testBlocksAReadBackForAnIncorrectOffer(): void
    {
        $observation = $this->observation();
        $observation['offer']['external']['id'] = 'FRAME-02';
        $this->expectException(LocalizedException::class);
        $this->adapter()->compare(self::TARGET, $this->mapping(), $observation, '100001');
    }

    public function testBlocksAnOutdatedSourceTranslation(): void
    {
        $this->expectExceptionMessage('translation_outdated');
        $this->adapter('pl_PL', 4, ['translation_outdated'])->preview(self::TARGET, $this->mapping());
    }

    public function testOmitsInapplicableTextAndResponsiblePerson(): void
    {
        $allegro = new Allegro();
        $mapping = $this->mapping();
        unset($mapping['responsible_person_id']);
        $approved = $allegro->mapping(self::TARGET, $mapping);
        self::assertSame(['responsible_producer_id' => self::PRODUCER], $allegro->listing(
            $approved,
            ['manufacturer_name' => 'Example manufacturer', 'warnings' => '']
        ));
    }

    public function testProductFeedPlanConsumesTheExactPreviewFields(): void
    {
        $output = $this->adapter()->preview(self::TARGET, $this->mapping());
        $listing = new Listing(new Marketplace($this->createStub(Http::class)));
        $plan = $listing->plan([
            'environment' => 'sandbox',
            'marketplace' => 'allegro-pl',
            'account' => '1001',
            'token_env' => 'ALLEGRO_TEST_TOKEN',
            'listing' => $output['listing'] + [
                'shipping_rates_id' => '33333333-4444-4555-a666-777777777777',
                'location' => ['countryCode' => 'PL', 'postCode' => '00-001', 'city' => 'Warsaw', 'province' => 'MAZOWIECKIE'],
                'offer_parameters' => [['id' => '11323', 'valuesIds' => ['11323_1']]],
            ],
        ], [
            'id' => 'FRAME-01',
            'title' => 'Example picture frame',
            'description' => 'Oak frame',
            'image_link' => 'https://store.example.test/frame.jpg',
            'condition' => 'new',
            'price' => '18.00 PLN',
            'quantity' => '4',
            'availability' => 'in_stock',
            'gtin' => '4009750243800',
            'category_id' => '257931',
        ]);
        $observation = $this->observation();
        $observation['offer']['productSet'][0] = $plan['product_entry'];
        self::assertSame([], (new Allegro())->differences($output, $observation, '100001'));
        self::assertSame(self::TARGET['sku'], $plan['payload']['external']['id']);
    }

    private function mapping(): array
    {
        return self::TARGET + [
            'profile_id' => 2,
            'revision' => 4,
            'approval_reference' => 'Merchant safety review 42',
            'text_only_reviewed' => true,
            'responsible_producer_id' => self::PRODUCER,
            'responsible_person_id' => self::PERSON,
        ];
    }

    private function observation(): array
    {
        return [
            'environment' => 'sandbox',
            'seller' => ['id' => '1001', 'baseMarketplace' => ['id' => 'allegro-pl']],
            'offer' => [
                'id' => '100001',
                'external' => ['id' => 'FRAME-01'],
                'language' => 'pl-PL',
                'publication' => ['marketplaces' => ['base' => ['id' => 'allegro-pl']]],
                'productSet' => [[
                    'responsibleProducer' => ['type' => 'ID', 'id' => self::PRODUCER],
                    'responsiblePerson' => ['id' => self::PERSON],
                    'safetyInformation' => ['type' => 'TEXT', 'description' => self::WARNING],
                ]],
            ],
        ];
    }

    private function batchHeader(): array
    {
        $header = $this->observation();
        unset($header['offer']);
        $header['seller']['email'] = 'private@example.test';
        $header['responsible_producers'] = [[
            'responsibleProducers' => [['id' => self::PRODUCER]],
            'count' => 1,
            'totalCount' => 4,
        ]];
        $header['responsible_persons'] = [[
            'responsiblePersons' => [['id' => self::PERSON]],
            'count' => 1,
            'totalCount' => 1,
        ]];
        return $header;
    }

    private function batchRow(string $offerId): array
    {
        $offer = $this->observation()['offer'];
        $offer['id'] = $offerId;
        unset($offer['productSet'][0]['responsibleProducer']['type']);
        return ['sku' => self::TARGET['sku'], 'offer_id' => $offerId, 'mapping' => $this->mapping(), 'offer' => $offer];
    }

    private function runBatch(array $lines, int $revision = 4): array
    {
        $adapter = $this->adapter('pl_PL', $revision);
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static fn ($area, $callback) => $callback());
        $tester = new CommandTester(new Feed($state, $adapter, new Json(), new Batch($adapter, new Allegro())));
        $path = tempnam(sys_get_temp_dir(), 'safety-batch-');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, implode("\n", array_map(
                static fn ($line) => is_array($line) ? json_encode($line, JSON_THROW_ON_ERROR) : $line,
                $lines
            )));
            $exit = $tester->execute([
                'operation' => 'compare-batch',
                '--store' => self::TARGET['store'],
                '--locale' => self::TARGET['locale'],
                '--environment' => self::TARGET['environment'],
                '--account' => self::TARGET['account'],
                '--marketplace' => self::TARGET['marketplace'],
                '--readback' => $path,
            ]);
            $rows = array_map(
                static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                explode("\n", trim($tester->getDisplay(true)))
            );
            return [$exit, $rows];
        } finally {
            unlink($path);
        }
    }

    private function adapter(string $locale = 'pl_PL', int $revision = 4, array $issues = ['panel_disabled']): Adapter
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('polish');
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createMock(StoreRepositoryInterface::class);
        $stores->method('get')->with('polish')->willReturn($store);
        $scope = $this->createMock(Scope::class);
        $scope->method('locale')->with(3)->willReturn($locale);
        $catalog = $this->createMock(Catalog::class);
        $product = ['id' => 15, 'sku' => 'FRAME-01'];
        $catalog->method('resolve')->with(3, [['sku' => 'FRAME-01', 'identifier' => '']])->willReturn([$product]);
        $coverage = $this->createMock(Coverage::class);
        $coverage->method('page')->with(3, [15 => $product])->willReturn([
            15 => ['profile' => 2, 'revision' => $revision, 'issues' => $issues],
        ]);
        $records = $this->createMock(Records::class);
        $records->method('offers')->with(3, [15])->willReturn([
            15 => [
                'profile_id' => 2,
                'revision' => $revision,
                'content' => [
                    'locale' => 'pl_PL',
                    'sku' => 'FRAME-01',
                    'panel' => [
                        'warnings' => self::WARNING,
                        'manufacturer_name' => 'Example manufacturer',
                        'manufacturer_address' => 'Do not include this address in the adapter output',
                        'responsible_name' => 'Example representative',
                        'document_path' => 'internal/reference.pdf',
                    ],
                ],
            ],
        ]);
        $records->method('profile')->with(2)->willReturn(['store_id' => 3, 'live_revision' => $revision]);
        return new Adapter(new Allegro(), $stores, $scope, $catalog, $coverage, $records);
    }

    public function testOneCatalogReadCoversDistinctProfilesAndIsolatesAStaleMapping(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('polish');
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createStub(StoreRepositoryInterface::class);
        $stores->method('get')->willReturn($store);
        $scope = $this->createStub(Scope::class);
        $scope->method('locale')->willReturn('pl_PL');
        $catalog = $this->createMock(Catalog::class);
        $items = [['sku' => 'A', 'identifier' => ''], ['sku' => 'B', 'identifier' => '']];
        $products = [10 => $items[0] + ['id' => 10], 11 => $items[1] + ['id' => 11]];
        $catalog->expects(self::once())->method('resolve')->with(3, $items)->willReturn(array_values($products));
        $coverage = $this->createMock(Coverage::class);
        $records = $this->createMock(Records::class);
        $offers = $reports = [];
        foreach ($products as $id => $product) {
            $reports[$id] = ['profile' => $id, 'revision' => 1, 'issues' => []];
            $offers[$id] = ['profile_id' => $id, 'revision' => 1, 'content' => [
                'locale' => 'pl_PL', 'sku' => $product['sku'], 'panel' => ['identifier' => 'Model ' . $id],
            ]];
        }
        $coverage->expects(self::once())->method('page')->with(3, $products)->willReturn($reports);
        $records->expects(self::once())->method('offers')->with(3, [10, 11])->willReturn($offers);
        $records->expects(self::once())->method('publicationPins')->with(3, [10, 11])->willReturn([10 => 1, 11 => 2]);
        $records->expects(self::never())->method('profile');
        $adapter = new Adapter(new Allegro(), $stores, $scope, $catalog, $coverage, $records);
        $first = ['sku' => 'A', 'profile_id' => 10, 'revision' => 1] + self::TARGET;
        $second = ['sku' => 'B', 'profile_id' => 11, 'revision' => 1] + self::TARGET;
        $result = $adapter->publications([2 => $first, 4 => $second, 5 => $first]);
        self::assertSame([2, 4, 5], array_keys($result));
        self::assertSame('Model 10', $result[2]['identifier']);
        self::assertInstanceOf(LocalizedException::class, $result[4]);
        self::assertSame($result[2], $result[5]);
    }
}
