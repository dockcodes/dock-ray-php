<?php

declare(strict_types=1);

use Dock\Ray\HttpClient\HttpClientFactory;
use Dock\Ray\Options;
use Http\Client\Common\EmulatedHttpAsyncClient;
use Http\Client\HttpAsyncClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

final class HttpClientFactoryTest extends TestCase
{
    public function testDoesNotRequireTheAbandonedMessageFactoryPackage(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);

        self::assertArrayNotHasKey('php-http/message-factory', $composer['require']);
    }

    public function testCreatesAClientFromTheBundledSymfonyHttpClient(): void
    {
        $client = $this->factory()->create(new Options(['token' => 'token', 'private_key' => 'key']));

        self::assertInstanceOf(HttpAsyncClient::class, $client);
    }

    /**
     * symfony/http-client < 6.3 (PHP 7.4 and 8.0) cannot load HttplugClient without
     * php-http/message-factory; the PSR-18 client must still deliver events.
     */
    public function testFallsBackToTheSymfonyPsr18ClientEmulatingAsync(): void
    {
        $method = new ReflectionMethod(HttpClientFactory::class, 'trySymfonyPsr18Client');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        self::assertInstanceOf(EmulatedHttpAsyncClient::class, $method->invoke($this->factory(), null));
        self::assertInstanceOf(EmulatedHttpAsyncClient::class, $method->invoke($this->factory(), 'http://proxy.test:3128'));
    }

    private function factory(): HttpClientFactory
    {
        return new HttpClientFactory(new Psr17Factory(), null, 'dockray-php-test', 'test');
    }
}
