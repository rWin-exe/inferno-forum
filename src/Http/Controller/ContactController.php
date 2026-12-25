<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Contact\ContactService;
use Inferno\Http\Controller;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Moderation\RegistrationBlocks;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\ContentFilter;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Security\RegistrationCheck;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Validation\Field;
use Time\Duration;

/**
 * The contact form: guests and members write to the team. Guests pass the
 * same check as at registration; everyone is held to a few messages an hour.
 */
final class ContactController extends Controller
{
    public function __construct(
        private readonly ContactService $contact,
        private readonly RegistrationCheck $check,
        private readonly RateLimiter $limiter,
        private readonly ContentFilter $filter,
        private readonly RegistrationBlocks $blocks,
        private readonly Settings $settings,
        private readonly Translator $translator,
    ) {
    }

    #[Get('/contact', name: 'contact')]
    public function form(Visitor $visitor): Response
    {
        $this->assertAvailable($visitor);
        $guest = $visitor->isGuest;
        return $this->render('contact/form', [
            'guest' => $guest,
            'formToken' => $this->check->formToken('contact'),
            'powChallenge' => $guest && $this->check->enabled() ? $this->check->challenge() : '',
            'powBits' => RegistrationCheck::BITS,
            'checkQuestion' => $guest ? $this->check->question() : '',
            'retentionDays' => $this->settings->int(Setting::ContactRetentionDays),
            'limits' => ['name' => ContactService::NAME_MAX, 'subject' => ContactService::SUBJECT_MAX, 'message' => ContactService::MESSAGE_MAX],
        ]);
    }

    #[Post('/contact', name: 'contact.submit')]
    public function send(Request $request, Visitor $visitor): Response
    {
        $this->assertAvailable($visitor);
        // Bots: a hidden field must stay empty, and the form is not sent the moment it arrives.
        if ($request->string('website') !== '' || !$this->check->isHumanForm('contact', $request->string('_form'))) {
            throw new ValidationException(['message' => $this->t('validation.invalid')]);
        }
        $subject = $visitor->user !== null ? 'member:' . $visitor->user->id : IpAddress::subnet($request->ip());
        $wait = $this->limiter->hit(RateLimiter::bucket('contact', $subject), 5, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $input = $this->validate($request, [
            'name' => Field::text()->max(ContactService::NAME_MAX),
            'email' => Field::text()->max(254),
            'subject' => Field::text()->required()->max(ContactService::SUBJECT_MAX),
            'message' => Field::textarea()->required()->max(ContactService::MESSAGE_MAX),
        ]);
        if ($visitor->isGuest) {
            if ($this->blocks->blocks($request->ip())) {
                throw new ValidationException(['message' => $this->t('contact.blocked')]);
            }
            if (!$this->check->passes($request->string('pow_challenge'), $request->string('pow'), $request->string('check_answer'))) {
                throw new ValidationException($this->check->question() !== ''
                    ? ['check_answer' => $this->t('auth.check_answer_wrong'), 'pow' => $this->t('auth.check_failed')]
                    : ['pow' => $this->t('auth.check_failed')]);
            }
            if ($this->filter->isEmailBlocked($input->string('email'))) {
                throw new ValidationException(['email' => $this->t('auth.email_domain_blocked')]);
            }
            // Several messages from one address in a short time are one person writing too much.
            $wait = $this->limiter->hit(RateLimiter::bucket('contact-email', mb_strtolower($input->string('email'))), 3, Duration::fromHours(1));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait);
            }
        }
        $message = $this->contact->send($visitor, $input->string('name'), $input->string('email'), $input->string('subject'), $input->string('message'), $this->translator->locale());
        $this->flash($this->t('contact.sent', ['email' => $message->email]));
        return $this->redirectTo('contact');
    }

    private function assertAvailable(Visitor $visitor): void
    {
        if ($this->contact->availableTo($visitor)) {
            return;
        }
        if ($visitor->isGuest && $this->contact->mode() === 'members') {
            throw new LoginRequiredException();
        }
        throw new NotFoundException();
    }
}
