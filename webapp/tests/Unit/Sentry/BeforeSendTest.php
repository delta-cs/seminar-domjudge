<?php declare(strict_types=1);

namespace App\Tests\Unit\Sentry;

use App\Sentry\BeforeSend;
use Generator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class BeforeSendTest extends TestCase
{
    /**
     * @dataProvider provideExceptions
     */
    public function testOnlyOurOwnErrorsAreSent(Throwable $exception, bool $sent): void
    {
        $event = (new BeforeSend())(Event::createEvent(), EventHint::fromArray(['exception' => $exception]));
        self::assertSame($sent, $event !== null);
    }

    public static function provideExceptions(): Generator
    {
        yield 'a page that does not exist' => [new NotFoundHttpException(), false];
        yield 'a malformed request' => [new SuspiciousOperationException(), false];
        yield 'an error of the server' => [new HttpException(500), true];
        yield 'a bug' => [new RuntimeException('Oops'), true];
    }

    public function testResetTokenIsNotSent(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://example.com/reset-password/abc_DEF-123', 'method' => 'GET']);
        $event->setTransaction('/reset-password/abc_DEF-123');
        $event->setExceptions([new ExceptionDataBag(new RuntimeException('GET /reset-password/abc_DEF-123 failed'))]);

        $sent = (new BeforeSend())($event);
        self::assertSame(['url' => 'https://example.com/reset-password/[removed]', 'method' => 'GET'], $sent?->getRequest());
        self::assertSame('/reset-password/[removed]', $sent->getTransaction());
        self::assertSame('GET /reset-password/[removed] failed', $sent->getExceptions()[0]->getValue());
    }

    public function testDuplicateValueIsNotSent(): void
    {
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new RuntimeException("Duplicate entry 'Jan O'Hara' for key 'username'"))]);
        self::assertSame(
            "Duplicate entry '[removed]' for key 'username'",
            (new BeforeSend())($event)?->getExceptions()[0]->getValue()
        );
    }
}
