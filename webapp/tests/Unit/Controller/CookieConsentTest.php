<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\EventSubscriber\LocaleSubscriber;
use App\Tests\Unit\BaseTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Google Analytics and Hotjar only load with the visitor's consent (#166).
 */
class CookieConsentTest extends BaseTestCase
{
    protected array $roles = [];

    private function withTracking(string $googleAnalytics, string $hotjar, callable $test): void
    {
        $this->withChangedConfiguration('google_analytics_tracking_id', $googleAnalytics, function () use ($hotjar, $test) {
            $this->withChangedConfiguration('hotjar_tracking_id', $hotjar, fn() => $test());
        });
    }

    public function testWithoutTrackingThereIsNothingToAskAbout(): void
    {
        $this->client->request('GET', '/help');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#cookie-consent');
        self::assertSelectorNotExists('[data-cookie-settings]');
        self::assertStringNotContainsString('domjudgeAnalytics', $this->client->getResponse()->getContent());
    }

    public function testTrackingWaitsForConsent(): void
    {
        $this->withTracking('G-TEST123', '1234567', function () {
            $this->client->request('GET', '/help');
            self::assertResponseIsSuccessful();
            $html = $this->client->getResponse()->getContent();

            // Neither tracker is in the page as such: the script adds them after consent.
            self::assertStringNotContainsString('<script async src="https://www.googletagmanager.com', $html);
            self::assertStringNotContainsString('_hjSettings={hjid:1234567', $html);
            self::assertStringContainsString('var gaId = "G-TEST123"', $html);
            self::assertStringContainsString('var hjId = "1234567"', $html);

            self::assertSelectorExists('#cookie-consent [data-cookie-consent="accept"]');
            self::assertSelectorExists('#cookie-consent [data-cookie-consent="necessary"]');
            self::assertSelectorTextContains('#cookie-consent', 'Google Analytics and Hotjar');
            self::assertSelectorExists('footer [data-cookie-settings]');
        });
    }

    public function testTheBannerNamesOnlyWhatIsUsedInTheVisitorsLanguage(): void
    {
        $this->withTracking('G-TEST123', '', function () {
            $this->client->getCookieJar()->set(new Cookie(LocaleSubscriber::COOKIE, 'cs'));
            $this->client->request('GET', '/help');
            self::assertSelectorTextContains('#cookie-consent', 'používáme také Google Analytics,');
            self::assertSelectorTextNotContains('#cookie-consent', 'Hotjar');
            self::assertSelectorTextContains('#cookie-consent', 'Jen nezbytné');
        });
    }
}
