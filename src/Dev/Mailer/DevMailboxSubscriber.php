<?php

declare(strict_types=1);

namespace App\Dev\Mailer;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Dev mailbox: captures outgoing email routed through the framework mailer to
 * var/dev_mailbox/*.eml.
 *
 * When the framework transport is the null mailer (MAILER_DSN=null://null) this
 * is the only record of a message, so without this subscriber emails silently
 * disappear. Mail sent through the admin-configured SMTP relay
 * (EmailService::usesDbSmtp(), i.e. mailer.host set) is delivered directly and
 * does NOT pass through here. Each captured message is written as a standard
 * .eml file (openable in Mail.app / Thunderbird) with the simulated clock
 * timestamp in the filename, which makes a simulated timeline easy
 * to inspect.
 *
 * Registered only in dev (src/Dev is excluded from the production container).
 */
class DevMailboxSubscriber implements EventSubscriberInterface
{
    /** @var list<array{file: string, to: string, subject: string, sent_at: string}> */
    private array $sent = [];

    private int $sequence = 0;

    public function __construct(
        private ClockInterface $clock,
        private string $projectDir,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => 'onMessage',
        ];
    }

    /** Archives each outgoing email to var/dev_mailbox/*.eml as it is sent. */
    public function onMessage(MessageEvent $event): void
    {
        $message = $event->getMessage();

        $to = '';
        $subject = '';

        if ($message instanceof Email) {
            $to = implode(', ', array_map(
                static fn($address) => $address->getAddress(),
                $message->getTo(),
            ));
            $subject = (string) $message->getSubject();
        }

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->sequence++;

        $dir = $this->projectDir . '/var/dev_mailbox';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $file = sprintf(
            '%s/%s_%03d_%s_%s.eml',
            $dir,
            $now->format('Y-m-d_His'),
            $this->sequence,
            $this->slug($to !== '' ? $to : 'unknown'),
            $this->slug($subject !== '' ? $subject : 'no-subject'),
        );

        file_put_contents($file, $message->toString());

        $this->sent[] = [
            'file' => $file,
            'to' => $to,
            'subject' => $subject,
            'sent_at' => $now->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Emails captured during the current process (used by the simulation report).
     *
     * @return list<array{file: string, to: string, subject: string, sent_at: string}>
     */
    public function getSent(): array
    {
        return $this->sent;
    }

    private function slug(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $value);

        return mb_substr(trim($value, '-'), 0, 60);
    }
}
