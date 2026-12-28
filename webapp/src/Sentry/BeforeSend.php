<?php declare(strict_types=1);

namespace App\Sentry;

use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The last look at an error before it is sent to the error tracker: leaves out what is the visitor's
 * mistake and not ours, and what sentry.yaml cannot hold back.
 */
class BeforeSend
{
    public function __invoke(Event $event, ?EventHint $hint = null): ?Event
    {
        $exception = $hint?->exception;
        if ($exception instanceof RequestExceptionInterface ||
            ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500)) {
            return null;
        }

        $request = $event->getRequest();
        if (isset($request['url'])) {
            $request['url'] = $this->clean($request['url']);
            $event->setRequest($request);
        }
        if ($event->getTransaction() !== null) {
            $event->setTransaction($this->clean($event->getTransaction()));
        }
        foreach ($event->getExceptions() as $data) {
            $data->setValue($this->clean($data->getValue()));
        }

        return $event;
    }

    private function clean(string $text): string
    {
        return (string)preg_replace([
            // The link in a forgotten password email: whoever has it can set the password.
            '#(/reset-password/)[A-Za-z0-9_-]+#',
            // MySQL quotes the value that is already there, such as somebody's name.
            "/(Duplicate entry ').*(' for key)/s",
        ], '$1[removed]$2', $text);
    }
}
