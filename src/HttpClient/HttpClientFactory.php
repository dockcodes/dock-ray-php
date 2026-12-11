<?php

declare(strict_types=1);

namespace Dock\Ray\HttpClient;

use Dock\Ray\HttpClient\Authentication\RayAuthentication;
use Dock\Ray\HttpClient\Plugin\GzipEncoderPlugin;
use Dock\Ray\Options;
use GuzzleHttp\RequestOptions as GuzzleHttpClientOptions;
use Http\Adapter\Guzzle7\Client as GuzzleHttpClient;
use Http\Client\Common\EmulatedHttpAsyncClient;
use Http\Client\Common\Plugin\AuthenticationPlugin;
use Http\Client\Common\Plugin\DecoderPlugin;
use Http\Client\Common\Plugin\ErrorPlugin;
use Http\Client\Common\Plugin\HeaderSetPlugin;
use Http\Client\Common\Plugin\RetryPlugin;
use Http\Client\Common\PluginClient;
use Http\Client\Curl\Client as CurlHttpClient;
use Http\Client\HttpAsyncClient as HttpAsyncClientInterface;
use Http\Discovery\HttpAsyncClientDiscovery;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\HttplugClient as SymfonyHttplugClient;
use Symfony\Component\HttpClient\Psr18Client as SymfonyPsr18Client;

final class HttpClientFactory implements HttpClientFactoryInterface
{
    private const DEFAULT_HTTP_TIMEOUT = 5;

    private const DEFAULT_HTTP_CONNECT_TIMEOUT = 2;

    private StreamFactoryInterface $streamFactory;

    private ?HttpAsyncClientInterface $httpClient;

    private string $sdkIdentifier;

    private string $sdkVersion;

    public function __construct(
        StreamFactoryInterface $streamFactory,
        ?HttpAsyncClientInterface $httpClient,
        string $sdkIdentifier,
        string $sdkVersion
    ) {
        $this->streamFactory = $streamFactory;
        $this->httpClient = $httpClient;
        $this->sdkIdentifier = $sdkIdentifier;
        $this->sdkVersion = $sdkVersion;
    }

    public function create(Options $options): HttpAsyncClientInterface
    {
        if (null === $options->getAuthData()) {
            throw new \RuntimeException('Cannot create an HTTP client without the DockRay credentials set in the options.');
        }

        if (null !== $this->httpClient && null !== $options->getHttpProxy()) {
            throw new \RuntimeException('The "http_proxy" option does not work together with a custom HTTP client.');
        }

        $plugins = [
            new HeaderSetPlugin(['User-Agent' => $this->sdkIdentifier . '/' . $this->sdkVersion]),
            new AuthenticationPlugin(new RayAuthentication($options)),
            new RetryPlugin(['retries' => $options->getSendAttempts()]),
            new ErrorPlugin(),
        ];

        if ($options->isCompressionEnabled()) {
            $plugins[] = new GzipEncoderPlugin($this->streamFactory);
            $plugins[] = new DecoderPlugin();
        }

        return new PluginClient($this->httpClient ?? $this->discoverHttpClient($options), $plugins);
    }

    private function discoverHttpClient(Options $options): HttpAsyncClientInterface
    {
        $proxy = $options->getHttpProxy();

        $client = $this->trySymfonyClient($proxy)
            ?? $this->tryGuzzleClient($proxy)
            ?? $this->tryCurlClient($proxy)
            ?? $this->trySymfonyPsr18Client($proxy);

        if (null !== $client) {
            return $client;
        }

        if (null !== $proxy) {
            throw new \RuntimeException('The "http_proxy" option requires either the "php-http/curl-client" or the "php-http/guzzle7-adapter" package to be installed.');
        }

        try {
            return HttpAsyncClientDiscovery::find();
        } catch (\Throwable $exception) {
            throw new \RuntimeException('DockRay found no usable HTTP client. The SDK ships with symfony/http-client; installing "php-http/curl-client" or "php-http/guzzle7-adapter" also resolves this.', 0, $exception);
        }
    }

    /**
     * Żaden kandydat nie ma prawa wywrócić aplikacji.
     *
     * `class_exists()` uruchamia autoloader, a niektóre klasy klientów rzucają
     * wyjątek już przy wczytaniu pliku, gdy brakuje ich własnej zależności -
     * tak robi `HttplugClient` z symfony/http-client starszego niż 6.3 bez
     * porzuconego pakietu `php-http/message-factory`, którego SDK już nie wymaga.
     * Niekompletna instalacja jednego klienta ma zejść na następnego, a nie zabić
     * żądanie, które monitorujemy.
     */
    private function trySymfonyClient(?string $proxy): ?HttpAsyncClientInterface
    {
        try {
            if (!class_exists(SymfonyHttplugClient::class)) {
                return null;
            }

            return new SymfonyHttplugClient(SymfonyHttpClient::create($this->symfonyConfig($proxy)));
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * Zapas dla symfony/http-client starszego niż 6.3 (jedyne wersje na PHP 7.4
     * i 8.0), gdy `HttplugClient` nie działa bez `php-http/message-factory`.
     * `Psr18Client` potrzebuje tylko PSR-17 i PSR-18; emulacja klienta
     * asynchronicznego wysyła zdarzenia tak samo, tylko synchronicznie.
     */
    private function trySymfonyPsr18Client(?string $proxy): ?HttpAsyncClientInterface
    {
        try {
            if (!class_exists(SymfonyPsr18Client::class)) {
                return null;
            }

            return new EmulatedHttpAsyncClient(
                new SymfonyPsr18Client(SymfonyHttpClient::create($this->symfonyConfig($proxy)))
            );
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function symfonyConfig(?string $proxy): array
    {
        $config = ['max_duration' => self::DEFAULT_HTTP_TIMEOUT];

        if (null !== $proxy) {
            $config['proxy'] = $proxy;
        }

        return $config;
    }

    private function tryGuzzleClient(?string $proxy): ?HttpAsyncClientInterface
    {
        try {
            if (!class_exists(GuzzleHttpClient::class)) {
                return null;
            }

            $config = [
                GuzzleHttpClientOptions::TIMEOUT => self::DEFAULT_HTTP_TIMEOUT,
                GuzzleHttpClientOptions::CONNECT_TIMEOUT => self::DEFAULT_HTTP_CONNECT_TIMEOUT,
            ];

            if (null !== $proxy) {
                $config[GuzzleHttpClientOptions::PROXY] = $proxy;
            }

            return GuzzleHttpClient::createWithConfig($config);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function tryCurlClient(?string $proxy): ?HttpAsyncClientInterface
    {
        try {
            if (!class_exists(CurlHttpClient::class)) {
                return null;
            }

            $config = [
                \CURLOPT_TIMEOUT => self::DEFAULT_HTTP_TIMEOUT,
                \CURLOPT_CONNECTTIMEOUT => self::DEFAULT_HTTP_CONNECT_TIMEOUT,
            ];

            if (null !== $proxy) {
                $config[\CURLOPT_PROXY] = $proxy;
            }

            return new CurlHttpClient(null, null, $config);
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
