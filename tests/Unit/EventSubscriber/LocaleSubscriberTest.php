<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\LocaleSubscriber;
use App\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

class LocaleSubscriberTest extends TestCase
{
    private SettingsService&MockObject $settings;

    protected function setUp(): void
    {
        $this->settings = $this->createMock(SettingsService::class);
    }

    public function testAdminFallsBackToEnForNonRussianOperatorPreference(): void
    {
        // EU / international instance (more than just ru enabled). The operator's
        // chosen language (carried in the session by LoginSuccessHandler) is German –
        // admin.* has no EU translations, so the admin UI falls back to en.
        $this->settings->method('getEnabledLanguages')->willReturn(['en', 'de', 'ru']);

        $event = $this->dispatch('/admin/users', 'de');

        $this->assertSame('en', $event->getRequest()->getLocale());
    }

    public function testAdminFollowsRussianOperatorPreference(): void
    {
        // EU / international instance, but the operator chose Russian: admin.* exists
        // in ru, so the admin UI must match the rest of the panel and render in ru.
        $this->settings->method('getEnabledLanguages')->willReturn(['en', 'de', 'ru']);

        $event = $this->dispatch('/admin/ns-servers', 'ru');

        $this->assertSame('ru', $event->getRequest()->getLocale());
    }

    public function testAdminFollowsEnglishOperatorPreference(): void
    {
        $this->settings->method('getEnabledLanguages')->willReturn(['en', 'de', 'ru']);

        $event = $this->dispatch('/admin/users', 'en');

        $this->assertSame('en', $event->getRequest()->getLocale());
    }

    public function testAdminPathPinnedToRuOnRussianOnlyInstance(): void
    {
        // ru is the sole enabled language – always ru, no session lookup.
        $this->settings->method('getEnabledLanguages')->willReturn(['ru']);

        $event = $this->dispatch('/admin/users', 'en');

        $this->assertSame('ru', $event->getRequest()->getLocale());
    }

    public function testAdminDefaultsToEnWithoutSessionLocale(): void
    {
        // No language carried in the session yet (e.g. fresh login redirect): en.
        $this->settings->method('getEnabledLanguages')->willReturn(['en', 'de']);

        $event = $this->dispatch('/admin');

        $this->assertSame('en', $event->getRequest()->getLocale());
    }

    public function testNonAdminPathFollowsTheSession(): void
    {
        $this->settings->method('getEnabledLanguages')->willReturn(['en', 'de', 'ru']);

        $this->assertSame('de', $this->dispatch('/dashboard', 'de')->getRequest()->getLocale());
    }

    public function testEveryPanelLoginStoresTheLanguageOfTheUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getLanguage')->willReturn('de');
        $user->method('getUserIdentifier')->willReturn('a@example.com');
        $request = Request::create('/dashboard');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $passport = new SelfValidatingPassport(new UserBadge('a@example.com', static fn (): User => $user));

        (new LocaleSubscriber($this->settings))->onLoginSuccess(new LoginSuccessEvent(
            $this->createMock(AuthenticatorInterface::class),
            $passport,
            $this->createMock(TokenInterface::class),
            $request,
            null,
            'main',
        ));

        $this->assertSame('de', $request->getSession()->get('_locale'));
    }

    private function dispatch(string $path, ?string $sessionLocale = null): RequestEvent
    {
        $subscriber = new LocaleSubscriber($this->settings);
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create($path);

        if ($sessionLocale !== null) {
            // Mirror how LoginSuccessHandler stores the operator's language, and make
            // hasPreviousSession() true by carrying the session cookie on the request.
            $session = new Session(new MockArraySessionStorage());
            $session->set('_locale', $sessionLocale);
            $request->setSession($session);
            $request->cookies->set($session->getName(), 'test');
        }

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $subscriber->onKernelRequest($event);

        return $event;
    }
}
