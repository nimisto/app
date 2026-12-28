<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\SettingsService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Resolves the request locale on kernel.request (priority 20). Precedence:
 * `/admin` is pinned to en/ru only (operator surface), then the session
 * locale (the user's language after a login), the Accept-Language header, and finally the primary language.  Only ever sets locales
 * in the enabled set, except that `/admin` falls back to en.
 */
class LocaleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private SettingsService $settingsService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onKernelRequest', 20]],
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    /**
     * Keeps the language of the user in the session at every panel login, with the
     * password or a "remember me" cookie: the locale is resolved before the user is known.
     */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($event->getFirewallName() === 'main' && $user instanceof User) {
            $event->getRequest()->getSession()->set('_locale', $user->getLanguage());
        }
    }

    /**
     * Sets the request locale from the precedence chain (admin pin → session → Accept-Language → primary),
     * clamped to the enabled set.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        $supportedLocales = $this->settingsService->getEnabledLanguages();

        // 0. Admin panel is en/ru only. The panel under /admin (ROLE_ADMIN, operator
        // only) has admin.* keys in en (base) + ru only – never the EU locales.
        // Resolve the admin locale from the operator's own language preference,
        // clamped to the two supported admin languages: ru if the operator chose
        // Russian, en otherwise (English or any EU locale, none of which have
        // admin.* translations). This keeps the UI consistent as the operator moves
        // between client pages (/dashboard, /zones, /settings/*) – which already
        // follow the profile language – and /admin. When ru is
        // the only enabled language, admin is ru as well.
        if (str_starts_with($request->getPathInfo(), '/admin')) {
            if ($supportedLocales === ['ru']) {
                $request->setLocale('ru');

                return;
            }

            // The security token is not populated yet at this priority (the
            // firewall authenticates later on kernel.request), so the operator's
            // language is read from the session, where onLoginSuccess() and the
            // profile form mirror their chosen language. ru if they picked Russian,
            // en for English or any EU locale (none have admin.* translations).
            $adminLocale = 'en';
            if ($request->hasPreviousSession()
                && $request->getSession()->get('_locale') === 'ru'
                && in_array('ru', $supportedLocales, true)
            ) {
                $adminLocale = 'ru';
            }
            $request->setLocale($adminLocale);

            return;
        }

        // 1. Session locale: the user's own, see onLoginSuccess(), or one a guest chose
        if ($request->hasPreviousSession()) {
            $sessionLocale = $request->getSession()->get('_locale');
            if ($sessionLocale !== null && in_array($sessionLocale, $supportedLocales, true)) {
                $request->setLocale($sessionLocale);

                return;
            }
        }

        // 2. Accept-Language header
        $preferredLocale = $request->getPreferredLanguage($supportedLocales);
        if ($preferredLocale !== null) {
            $request->setLocale($preferredLocale);

            return;
        }

        // 3. Default – use primary language
        $request->setLocale($this->settingsService->getPrimaryLanguage());
    }
}
