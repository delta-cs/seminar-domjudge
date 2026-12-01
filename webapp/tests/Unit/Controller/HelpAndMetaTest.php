<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\EventSubscriber\LocaleSubscriber;
use App\Tests\Unit\BaseTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Links to help sections (#13), the online editor's help (#66) and the meta tags (#85).
 */
class HelpAndMetaTest extends BaseTestCase
{
    protected array $roles = [];

    public function testEverySectionHasAnAnchorAndALinkToIt(): void
    {
        $crawler = $this->client->request('GET', '/help');
        self::assertResponseIsSuccessful();

        $sections = $crawler->filter('.help-section');
        self::assertGreaterThan(5, $sections->count());
        foreach ($sections as $section) {
            $anchor = $section->getAttribute('id');
            self::assertMatchesRegularExpression('/^[a-z]+$/', $anchor);
            self::assertCount(1, $crawler->filter("#{$anchor} a.help-anchor[href=\"#{$anchor}\"]"));
        }
        self::assertSelectorExists('#registration');
        self::assertSelectorExists('#editor');
    }

    public function testTheEditorSectionInBothLanguages(): void
    {
        $this->client->request('GET', '/help');
        self::assertSelectorTextContains('#editor', 'Save & Submit');

        $this->client->getCookieJar()->set(new Cookie(LocaleSubscriber::COOKIE, 'cs'));
        $this->client->request('GET', '/help');
        self::assertSelectorTextContains('#editor', 'Uložit a odevzdat');
    }

    public function testPagesDescribeThemselvesForLinkPreviews(): void
    {
        $crawler = $this->client->request('GET', '/help');
        self::assertResponseIsSuccessful();

        $meta = fn(string $selector) => $crawler->filter($selector)->attr('content');
        self::assertStringContainsString('automatic judging', $meta('meta[name="description"]'));
        self::assertSame($meta('meta[name="description"]'), $meta('meta[property="og:description"]'));
        self::assertSame(trim($crawler->filter('title')->text()), $meta('meta[property="og:title"]'));
        self::assertSame('http://localhost/help', $meta('meta[property="og:url"]'));
        self::assertMatchesRegularExpression('#^http://localhost/web-app-manifest-512x512\.png#',
            $meta('meta[property="og:image"]'));

        $this->client->getCookieJar()->set(new Cookie(LocaleSubscriber::COOKIE, 'cs'));
        $crawler = $this->client->request('GET', '/help');
        self::assertStringContainsString('automatickým vyhodnocením',
            $crawler->filter('meta[name="description"]')->attr('content'));
        self::assertSame('cs_CZ', $crawler->filter('meta[property="og:locale"]')->attr('content'));
    }
}
