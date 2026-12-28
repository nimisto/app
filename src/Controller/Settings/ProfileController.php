<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\ProfileService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel settings UI for the logged-in user's own profile (display name, UI
 * language, timezone): `/settings/profile` (GET form, POST save). Delegates
 * validation and persistence to ProfileService.
 *
 * @see \App\Service\ProfileService the profile logic and timezone picker
 */
class ProfileController extends AbstractController
{
    public function __construct(
        private ProfileService $profileService,
    ) {
    }

    /**
     * Render the profile form (GET) or apply an update (POST).
     */
    #[Route('/settings/profile', name: 'profile_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($request->isMethod('POST')) {
            return $this->handleProfileUpdate($request, $user);
        }

        return $this->render('settings/profile.html.twig', $this->buildTemplateContext($user));
    }

    /**
     * Validate the CSRF token (`profile_edit`) and the `name`/`language`/
     * `timezone` payload; re-render the form with errors on failure, otherwise
     * persist the new locale into the session and redirect back with a flash.
     */
    private function handleProfileUpdate(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('profile_edit', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('profile_edit');
        }

        $errors = $this->profileService->updateProfile(
            $user,
            $request->getPayload()->getString('name'),
            $request->getPayload()->getString('language'),
            $request->getPayload()->getString('timezone'),
        );

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            $submittedTz = $request->getPayload()->getString('timezone');

            return $this->render('settings/profile.html.twig', array_merge(
                $this->buildTemplateContext($user),
                [
                    'errors' => $errors,
                    'name' => $request->getPayload()->getString('name'),
                    'language' => $request->getPayload()->getString('language'),
                    'timezone' => $submittedTz,
                    'timezone_choices' => ProfileService::getTimezoneChoices($submittedTz),
                ]
            ));
        }

        $request->getSession()->set('_locale', $request->getPayload()->getString('language'));

        $this->addFlash('success', 'settings.profile_updated');

        return $this->redirectToRoute('profile_edit');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTemplateContext(User $user): array
    {
        return [
            'errors' => [],
            'name' => $user->getName(),
            'email' => $user->getEmail(),
            'language' => $user->getLanguage(),
            'timezone' => $user->getTimezone(),
            'languages' => $this->profileService->getSupportedLanguages(),
            'timezone_choices' => ProfileService::getTimezoneChoices($user->getTimezone()),
        ];
    }
}
