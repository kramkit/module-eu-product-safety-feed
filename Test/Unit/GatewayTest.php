<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Test\Unit;

use GuzzleHttp\Psr7\Response;
use KramKit\EuProductSafetyFeed\Model\Direct\Connections;
use KramKit\EuProductSafetyFeed\Model\Direct\Gateway;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\DeploymentConfig\Reader;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Config\File\ConfigFilePool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\DriverPool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GatewayTest extends TestCase
{
    private const TOKEN = 'fixture-access-token';
    private const TOKEN_ENV = 'KRAMKIT_SAFETY_GATEWAY_TEST_TOKEN';
    private const ALLEGRO_MEDIA = 'application/vnd.allegro.public.v1+json';
    private const COMMAND_PATH = '/sale/offer-modification-commands/12345678-1234-4123-a123-123456789012';
    private const ALLEGRO_TARGET = [
        'environment' => 'sandbox',
        'account' => '1001',
        'marketplace' => 'allegro-pl',
        'store' => 'polish',
        'locale' => 'pl_PL',
    ];

    #[DataProvider('readRoutes')]
    public function testRoutesReadToTheExactProviderHost(
        string $channel,
        string $environment,
        string $path,
        string $url,
        string $media
    ): void {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->with(
            'GET',
            $url,
            self::TOKEN,
            self::callback(static function (array $options) use ($media): bool {
                self::assertSame(['limit' => 1], $options['query']);
                self::assertSame(['Accept' => $media, 'Accept-Language' => 'pl-PL'], $options['headers']);
                self::assertIsCallable($options['progress']);
                return true;
            })
        )->willReturn(new Response(200, [], '{"id":"1001"}'));

        self::assertSame(['id' => '1001'], (new Gateway($http, $channel, $environment, self::TOKEN, false))->get(
            $path,
            ['limit' => 1],
            ['Accept-Language' => 'pl-PL']
        ));
    }

    public static function readRoutes(): array
    {
        return [
            'Allegro sandbox' => [
                'allegro', 'sandbox', '/me', 'https://api.allegro.pl.allegrosandbox.pl/me', self::ALLEGRO_MEDIA,
            ],
            'Allegro production' => [
                'allegro', 'production', '/me', 'https://api.allegro.pl/me', self::ALLEGRO_MEDIA,
            ],
            'eBay sandbox identity' => [
                'ebay', 'sandbox', '/commerce/identity/v1/user',
                'https://apiz.sandbox.ebay.com/commerce/identity/v1/user', 'application/json',
            ],
            'eBay production identity' => [
                'ebay', 'production', '/commerce/identity/v1/user',
                'https://apiz.ebay.com/commerce/identity/v1/user', 'application/json',
            ],
            'eBay sandbox listing' => [
                'ebay', 'sandbox', '/sell/inventory/v1/offer/123',
                'https://api.sandbox.ebay.com/sell/inventory/v1/offer/123', 'application/json',
            ],
            'eBay production SKU' => [
                'ebay', 'production', '/sell/inventory/v1/inventory_item/FRAME%20A',
                'https://api.ebay.com/sell/inventory/v1/inventory_item/FRAME%20A', 'application/json',
            ],
        ];
    }

    #[DataProvider('invalidPaths')]
    public function testDisallowedPathsNeverReachTheHttpClient(string $channel, string $path): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Unsupported marketplace endpoint.');
        (new Gateway($http, $channel, 'sandbox', self::TOKEN, false))->get($path);
    }

    public static function invalidPaths(): array
    {
        return [
            'absolute URI' => ['allegro', 'https://api.allegro.pl/me'],
            'scheme-relative URI' => ['allegro', '//api.allegro.pl/me'],
            'other API' => ['allegro', '/commerce/identity/v1/user'],
            'embedded query' => ['allegro', '/me?account=123'],
            'unapproved Allegro endpoint' => ['allegro', '/sale/offers'],
            'unapproved eBay endpoint' => ['ebay', '/sell/inventory/v1/location/example'],
            'encoded traversal segment' => ['ebay', '/sell/inventory/v1/inventory_item/%2e%2e'],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testUnusableResponseBlocksRead(int $status, string $body, string $message): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturn(new Response($status, [], $body));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Gateway($http, 'allegro', 'sandbox', self::TOKEN, false))->get('/me');
    }

    public static function invalidResponses(): array
    {
        return [
            'asynchronous response' => [202, '{"id":"1001"}', 'Expected a bounded JSON object'],
            'list response' => [200, '[{"id":"1001"}]', 'Expected a bounded JSON object'],
            'invalid JSON' => [200, '{"id":"1001"', 'unreadable JSON'],
            'empty object' => [200, '{}', 'did not return the requested record'],
            'error response' => [200, '{"error":"unauthorized"}', 'did not return the requested record'],
            'errors response' => [200, '{"errors":[{"code":"UNAVAILABLE"}]}', 'did not return the requested record'],
        ];
    }

    public function testOversizedTransferAbortsAtTheBound(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->willReturnCallback(
            static function (string $method, string $url, string $token, array $options): Response {
                $options['progress'](0, 5242880);
                $options['progress'](0, 5242881);
                return new Response(200, [], '{"id":"1001"}');
            }
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('exceeded the size limit');
        (new Gateway($http, 'allegro', 'sandbox', self::TOKEN, false))->get('/me');
    }

    #[DataProvider('blockedWrites')]
    public function testOnlyConfiguredAllegroCommandWritesReachHttp(string $channel, bool $write, string $path): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('cannot submit that update');
        (new Gateway($http, $channel, 'sandbox', self::TOKEN, $write))->put($path, []);
    }

    public static function blockedWrites(): array
    {
        return [
            'read-only Allegro' => ['allegro', false, self::COMMAND_PATH],
            'eBay transport stays read-only' => ['ebay', true, self::COMMAND_PATH],
            'Allegro full offer' => ['allegro', true, '/sale/product-offers/100001'],
            'Allegro command report path' => ['allegro', true, self::COMMAND_PATH . '/tasks'],
        ];
    }

    #[DataProvider('writeStatuses')]
    public function testAllegroWriteRequiresCommandRegistration(int $status): void
    {
        $body = [
            'modification' => ['safetyInformation' => ['type' => 'TEXT', 'description' => 'Use protective gloves.']],
            'offerCriteria' => [['offers' => [['id' => '100001']], 'type' => 'CONTAINS_OFFERS']],
        ];
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->with(
            'PUT',
            'https://api.allegro.pl.allegrosandbox.pl' . self::COMMAND_PATH,
            self::TOKEN,
            self::callback(static function (array $options) use ($body): bool {
                self::assertSame(
                    ['Accept' => self::ALLEGRO_MEDIA, 'Content-Type' => self::ALLEGRO_MEDIA],
                    $options['headers']
                );
                self::assertSame($body, $options['json']);
                return true;
            })
        )->willReturn(new Response($status));

        if ($status !== 201) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('did not confirm command registration');
        }
        (new Gateway($http, 'allegro', 'sandbox', self::TOKEN, true))->put(self::COMMAND_PATH, $body);
    }

    public static function writeStatuses(): array
    {
        return ['registered' => [201], 'unexpected accepted' => [202], 'unexpected success' => [204]];
    }

    #[DataProvider('scopePins')]
    public function testConnectionMustMatchEveryTargetPin(string $field, mixed $value): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $connections = $this->connections($http);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('does not authorize the requested ' . $field);
        $connections->open('workshop_pl', 'allegro', [$field => $value] + self::ALLEGRO_TARGET, false);
    }

    public static function scopePins(): array
    {
        return [
            'environment' => ['environment', 'production'],
            'account type' => ['account', 1001],
            'marketplace' => ['marketplace', 'allegro-cz'],
            'store' => ['store', 'another_store'],
            'locale' => ['locale', 'cs_CZ'],
        ];
    }

    #[DataProvider('disabledConnections')]
    public function testConnectionNeedsExplicitEnablementAndWritePermission(
        array $overrides,
        string $channel,
        string $message
    ): void {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->connections($http, $overrides)->open('workshop_pl', $channel, self::ALLEGRO_TARGET, true);
    }

    public static function disabledConnections(): array
    {
        return [
            'disabled' => [['enabled' => false], 'allegro', 'Choose an enabled marketplace connection'],
            'channel mismatch' => [[], 'ebay', 'Choose an enabled marketplace connection'],
            'read-only' => [['allow_writes' => false], 'allegro', 'Safety updates are disabled'],
            'eBay stays read-only' => [['channel' => 'ebay'], 'ebay', 'Safety updates are disabled'],
        ];
    }

    public function testPinnedConnectionReadsCredentialFromTheEnvironment(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::once())->method('request')->with(
            'GET',
            'https://api.allegro.pl.allegrosandbox.pl/me',
            self::TOKEN
        )->willReturn(new Response(200, [], '{"id":"1001"}'));
        $oldToken = getenv(self::TOKEN_ENV);
        try {
            putenv(self::TOKEN_ENV . '=' . self::TOKEN);
            $gateway = $this->connections($http)->open('workshop_pl', 'allegro', self::ALLEGRO_TARGET, false);
            self::assertSame(['id' => '1001'], $gateway->get('/me'));
        } finally {
            putenv($oldToken === false ? self::TOKEN_ENV : self::TOKEN_ENV . '=' . $oldToken);
        }
    }

    public function testInvalidCredentialDoesNotReachHttp(): void
    {
        $http = $this->createMock(Http::class);
        $http->expects(self::never())->method('request');
        $oldToken = getenv(self::TOKEN_ENV);
        try {
            putenv(self::TOKEN_ENV . '=invalid token');
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('Configure a valid access token');
            $this->connections($http)->open('workshop_pl', 'allegro', self::ALLEGRO_TARGET, false);
        } finally {
            putenv($oldToken === false ? self::TOKEN_ENV : self::TOKEN_ENV . '=' . $oldToken);
        }
    }

    private function connections(Http $http, array $overrides = []): Connections
    {
        $reader = new Reader(new DirectoryList(__DIR__), new DriverPool(), new ConfigFilePool(), 'gateway-fixture.php');
        $settings = $overrides + self::ALLEGRO_TARGET + [
            'enabled' => true,
            'allow_writes' => true,
            'channel' => 'allegro',
            'token_env' => self::TOKEN_ENV,
        ];
        return new Connections(new DeploymentConfig($reader, [
            'kramkit_safety_direct' => ['workshop_pl' => $settings],
        ]), $http);
    }
}
