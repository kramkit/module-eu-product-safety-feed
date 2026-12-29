<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Test\Unit;

use KramKit\EuProductSafetyFeed\Model\Adapter;
use KramKit\EuProductSafetyFeed\Model\Allegro;
use KramKit\EuProductSafetyFeed\Model\Direct\AllegroChannel;
use KramKit\EuProductSafetyFeed\Model\Direct\Connections;
use KramKit\EuProductSafetyFeed\Model\Direct\EbayChannel;
use KramKit\EuProductSafetyFeed\Model\Direct\Gateway;
use KramKit\EuProductSafetyFeed\Model\Direct\Journal;
use KramKit\EuProductSafetyFeed\Model\Direct\Workflow;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class DirectWorkflowTest extends TestCase
{
    private const TARGET = [
        'store' => 'polish', 'locale' => 'pl_PL', 'environment' => 'sandbox', 'account' => '101',
        'marketplace' => 'allegro-pl', 'sku' => 'R-1', 'offer_id' => '123',
    ];
    private const MAPPING = self::TARGET + ['profile_id' => 1, 'revision' => 4, 'approval_reference' => 'Internal'];
    private const ID = '4a307906-62b8-4c7a-bd37-b343774ed082';
    private const REVIEW = [
        'differences' => ['safety_information'], 'identity' => ['product_id' => 'A'],
        'before' => ['product_id' => 'A', 'text' => 'Original'],
        'change' => ['safetyInformation' => ['description' => 'Reviewed']],
        'suggestion' => ['safetyInformation' => ['description' => 'Reviewed']],
    ];

    private array $row = [];
    private array $review = self::REVIEW;
    private array $history = [];
    private array $summary = [];
    private array $panel = ['warnings' => 'Reviewed'];
    private Workflow $service;

    private function setupWorkflow(?\Throwable $error = null): void
    {
        $journal = $this->createStub(Journal::class);
        $journal->method('plan')->willReturnCallback(function ($key, $scope, $identity, $digest) {
            return $this->row = [
                'status' => 'planned', 'plan_hash' => $digest, 'identity_hash' => $identity, 'scope_hash' => $scope,
                'command_id' => self::ID, 'expires_at' => time() + 900,
            ];
        });
        $journal->method('find')->willReturnCallback(function ($id, $scope) {
            self::assertSame(self::ID, $id);
            self::assertSame($this->row['scope_hash'], $scope);
            return $this->row;
        });
        $journal->method('transition')->willReturnCallback(function ($id, $from, $to) {
            self::assertSame($this->row['status'], $from);
            $this->history[] = $this->row['status'] = $to;
        });

        $api = $this->createStub(Gateway::class);
        $api->method('get')->willReturnCallback(fn ($path) => match ($path) {
            '/me' => ['id' => '101', 'baseMarketplace' => ['id' => 'allegro-pl']],
            '/sale/offer-modification-commands/' . self::ID => $this->summary,
        });
        $connections = $this->createStub(Connections::class);
        $connections->method('open')->willReturn($api);
        $adapter = $this->createStub(Adapter::class);
        $adapter->method('publication')->willReturnCallback(fn () => $this->panel);
        $allegro = $this->createStub(AllegroChannel::class);
        $allegro->method('inspect')->willReturnCallback(fn () => $this->review);
        $allegro->method('send')->willReturnCallback(function ($api, $target, $change) use ($error) {
            $this->history[] = $this->row['status'] === 'dispatching' && $target['command_id'] === self::ID
                && $change === self::REVIEW['change'] ? 'sent' : 'invalid';
            if ($error) {
                throw $error;
            }
        });
        $this->service = new Workflow(
            $adapter,
            $connections,
            $journal,
            $allegro,
            $this->createStub(EbayChannel::class),
            new Allegro()
        );
    }

    private function perform(string $op): array
    {
        return $this->service->run(
            $op,
            'shop',
            'allegro',
            self::TARGET,
            self::MAPPING,
            in_array($op, ['check', 'plan'], true) ? null : self::ID,
            $op === 'apply'
        );
    }

    public function testReadsAreRedactedAndNoChangeProducesNoPlan(): void
    {
        $this->setupWorkflow();
        $check = $this->perform('check');
        self::assertSame('different', $check['status']);
        self::assertSame(['safety_information'], $check['differences']);
        self::assertStringNotContainsString('Reviewed', json_encode($check));
        self::assertStringNotContainsString('Internal', json_encode($check));
        $shown = $this->service->run('plan', 'shop', 'allegro', self::TARGET, self::MAPPING, null, false, true);
        self::assertSame(self::REVIEW['suggestion'], $shown['suggestion']);
        $this->review = ['differences' => [], 'change' => null] + self::REVIEW;
        self::assertSame('matched', $this->perform('plan')['status']);
        $this->review['reason'] = 'unsupported';
        self::assertSame('blocked', $this->perform('check')['status']);
        self::assertSame([], $this->history);
    }

    public function testConfirmationAndExactScopeAreRequired(): void
    {
        $this->setupWorkflow();
        foreach ([['apply', self::MAPPING, false], ['apply', ['sku' => 'other'] + self::MAPPING, true],
            ['check', self::MAPPING, true], ['plan', ['revision' => '4'] + self::MAPPING, false]] as [$op, $map, $flag]) {
            try {
                $this->service->run($op, 'shop', 'allegro', self::TARGET, $map, $op === 'apply' ? self::ID : null, $flag);
                self::fail('The invalid request was accepted.');
            } catch (LocalizedException $error) {
                self::assertSame([], $this->history);
            }
        }
    }

    public function testReviewInvalidatedByRemoteDriftAndCancellation(): void
    {
        $this->setupWorkflow();
        $this->perform('plan');
        $this->review['before']['text'] = 'Edited';
        try {
            $this->perform('apply');
            self::fail('Remote drift was accepted.');
        } catch (LocalizedException $error) {
            self::assertSame([], $this->history);
        }
        self::assertSame('cancelled', $this->perform('cancel')['status']);
        $this->expectException(LocalizedException::class);
        $this->perform('apply');
    }

    public function testOneHandoffAndIndependentReadAfterSuccess(): void
    {
        $this->setupWorkflow();
        $this->perform('plan');
        self::assertSame('submitted', $this->perform('apply')['status']);
        self::assertSame(['dispatching', 'sent', 'submitted'], $this->history);
        $this->summary = ['id' => self::ID, 'completedAt' => null];
        self::assertSame('pending', $this->perform('observe')['status']);
        $this->summary = $this->completed();
        $this->review['differences'] = [];
        self::assertSame('verified', $this->perform('observe')['status']);
        self::assertSame('verified', $this->perform('observe')['status']);
        self::assertSame(['dispatching', 'sent', 'submitted', 'verified'], $this->history);
        $this->expectException(LocalizedException::class);
        $this->perform('apply');
    }

    public function testAcceptanceAloneCannotVerifySafety(): void
    {
        $this->setupWorkflow();
        $this->perform('plan');
        $this->perform('apply');
        $this->summary = $this->completed();
        $this->review['identity']['product_id'] = 'B';
        $this->review['differences'] = [];
        self::assertSame('review_required', $this->perform('observe')['status']);
    }

    public function testUnsentPlanCannotBeObservedAsACompletedUpdate(): void
    {
        $this->setupWorkflow();
        $this->perform('plan');
        $this->expectException(LocalizedException::class);
        $this->perform('observe');
    }

    public function testTimeoutRetainsTheReservationAndDoesNotReplay(): void
    {
        $this->setupWorkflow(new Failure('network', true, true));
        $this->perform('plan');
        self::assertSame('uncertain', $this->perform('apply')['status']);
        self::assertSame('uncertain', $this->perform('status')['status']);
        $this->summary = $this->completed(false);
        self::assertSame('failed', $this->perform('observe')['status']);
        self::assertSame(['dispatching', 'sent', 'uncertain', 'failed'], $this->history);
    }

    private function completed(bool $success = true): array
    {
        return ['id' => self::ID, 'completedAt' => '2026-01-01T00:00:00Z',
            'taskCount' => ['total' => 1, 'success' => (int)$success, 'failed' => (int)!$success]];
    }
}
