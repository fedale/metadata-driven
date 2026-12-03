<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Shared\SystemLog\SystemAdminLog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The system's settings, on the console (its system admins, security.yaml): the theme and the
 * language of every workspace that chooses none, and of the console.
 */
final class ConsoleSettingsController extends AbstractController
{
    public function __construct(
        private readonly PreferenceForm $form,
        private readonly TranslatorInterface $translator,
        private readonly SystemAdminLog $log,
    ) {
    }

    #[Route('/console/settings', name: 'console_settings', methods: ['GET', 'POST'])]
    public function show(Request $request): Response
    {
        $form = $this->form->handle(PreferenceLevel::System, $request);
        if ($form->isSubmitted() && $form->isValid()) {
            $changes = self::changes($form);
            if ([] !== $changes) {
                $this->log->record('settings.system_changed', details: $changes);
            }
            $this->addFlash('success', $this->translator->trans('preference.saved'));

            return $this->redirectToRoute('console_settings', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('preference/settings.html.twig', [
            'level' => PreferenceLevel::System->value,
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The preferences the form changed, each with its old and its new value (null: not chosen,
     * the default applies).
     *
     * @param FormInterface<mixed> $form
     *
     * @return array<string, array{old: ?string, new: ?string}>
     */
    private static function changes(FormInterface $form): array
    {
        $before = $form->getConfig()->getData();
        $changes = [];
        foreach (Preference::cases() as $preference) {
            $old = \is_array($before) && \is_string($before[$preference->value] ?? null) && '' !== $before[$preference->value] ? $before[$preference->value] : null;
            $new = $form->get($preference->value)->getData();
            $new = \is_string($new) && '' !== $new ? $new : null;
            if ($old !== $new) {
                $changes[$preference->value] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }
}
