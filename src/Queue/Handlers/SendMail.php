<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\I18n\Translator;
use Inferno\Mail\Mailer;
use Inferno\Mail\MailLog;
use Inferno\Mail\RecipientRefused;
use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\View\Runtime;
use Override;

/**
 * Sends one e-mail, written in the recipient's language. The payload holds
 * only scalars, so a job can wait and be retried safely.
 */
final readonly class SendMail implements JobHandler
{
    public const string TYPE = 'mail';

    public function __construct(
        private Mailer $mailer,
        private Translator $translator,
        private Settings $settings,
        private MailLog $log,
    ) {
    }

    /**
     * Queues an e-mail. $data may hold lists of scalars for the template.
     *
     * @param array<string, scalar> $subjectArguments
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     * @param string $timezone the recipient's time zone, for times in the message ('' for the board's)
     */
    public static function queue(JobQueue $queue, string $to, string $toName, string $locale, string $subjectKey, array $subjectArguments, string $template, array $data, array $headers = [], string $timezone = ''): int
    {
        return $queue->push(self::TYPE, [
            'to' => $to,
            'to_name' => $toName,
            'locale' => $locale,
            'timezone' => $timezone,
            'subject' => ['key' => $subjectKey, 'arguments' => $subjectArguments],
            'template' => $template,
            'data' => $data,
            'headers' => $headers,
            // The same for every attempt, so that the log knows them as one e-mail.
            'token' => Mailer::token(),
        ]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $to = $payload['to'] ?? null;
        $template = $payload['template'] ?? null;
        if (!is_string($to) || $to === '' || !is_string($template) || preg_match('/^[a-z_]+$/', $template) !== 1) {
            throw new \InvalidArgumentException('Invalid e-mail job.');
        }
        // Queued before the address stopped working.
        if (in_array($template, MailLog::NOTIFICATIONS, true) && $this->log->isUnreachable($to)) {
            return;
        }
        $subject = Value::map($payload['subject'] ?? null);
        $data = Value::map($payload['data'] ?? null);

        $previous = $this->translator->locale();
        $previousZone = Runtime::timezone()->getName();
        $this->translator->setLocale(Value::string($payload['locale'] ?? null, $previous));
        Runtime::setTimezone(Value::nonEmptyString($payload['timezone'] ?? null) ?? $this->settings->string(Setting::DefaultTimezone));
        try {
            $this->mailer->send(
                $to,
                $this->translator->get(Value::string($subject['key'] ?? null), Value::map($subject['arguments'] ?? null)),
                $template,
                [...$data, 'locale' => $this->translator->locale()],
                Value::string($payload['to_name'] ?? null),
                Value::stringMap($payload['headers'] ?? null),
                Value::string($payload['token'] ?? null),
            );
        } catch (RecipientRefused $e) {
            // An address that does not exist will not on the next attempt either; the log has it.
            if (!$e->isAddress) {
                throw $e;
            }
        } finally {
            $this->translator->setLocale($previous);
            Runtime::setTimezone($previousZone);
        }
    }
}
