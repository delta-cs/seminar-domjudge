<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Tests\Unit\BaseTestCase;

/**
 * Behind a reverse proxy (#165): a trusted proxy's X-Forwarded-* headers are believed, so links,
 * assets and absolute URLs carry the path prefix the proxy strips and the protocol the client used.
 * The tests trust 10.0.0.0/8 (.env.test).
 */
class ProxyTest extends BaseTestCase
{
    protected array $roles = [];

    private function requestThrough(string $proxyAddress): void
    {
        $this->client->request('GET', '/help', server: [
            'REMOTE_ADDR' => $proxyAddress,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_PREFIX' => '/domjudge',
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testATrustedProxySetsThePrefixAndTheProtocol(): void
    {
        $this->requestThrough('10.1.2.3');
        $crawler = $this->client->getCrawler();

        // Stylesheets and links go through the proxy's prefix, not to the root.
        $stylesheet = $crawler->filter('link[rel="stylesheet"]')->first()->attr('href');
        self::assertStringStartsWith('/domjudge/', $stylesheet);
        self::assertStringStartsWith('/domjudge/', $crawler->filter('a[href$="/help"]')->first()->attr('href'));
        // Absolute URLs use the client's protocol.
        self::assertSame('https://localhost/domjudge/help',
            $crawler->filter('meta[property="og:url"]')->attr('content'));
        self::assertSame('203.0.113.7', $this->client->getRequest()->getClientIp());
    }

    public function testAnUntrustedSenderCannotPretend(): void
    {
        $this->requestThrough('192.0.2.50');
        $crawler = $this->client->getCrawler();

        self::assertStringStartsWith('/', $crawler->filter('link[rel="stylesheet"]')->first()->attr('href'));
        self::assertStringStartsNotWith('/domjudge/', $crawler->filter('link[rel="stylesheet"]')->first()->attr('href'));
        self::assertSame('http://localhost/help', $crawler->filter('meta[property="og:url"]')->attr('content'));
        self::assertSame('192.0.2.50', $this->client->getRequest()->getClientIp());
    }
}
