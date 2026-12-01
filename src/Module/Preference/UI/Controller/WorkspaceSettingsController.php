<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Application\Branding\NoteSetting;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Shared\Message\MessageTranslator;
use Fedale\GridviewBundle\Form\Control\NullableColorType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The workspace's settings, for whoever holds admin.settings: its theme, its language and its
 * formats, the defaults of its members and of its pages before signing in; and its branding.
 */
final class WorkspaceSettingsController extends AbstractController
{
    public function __construct(
        private readonly AccessCheckerInterface $access,
        private readonly PreferenceForm $form,
        private readonly TranslatorInterface $translator,
        private readonly FormFactoryInterface $forms,
        private readonly WorkspaceBranding $branding,
    ) {
    }

    #[Route('/admin/settings', name: 'admin_settings', methods: ['GET', 'POST'])]
    public function show(Request $request, MessageTranslator $messages): Response
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the workspace.');
        }
        $form = $this->form->handle(PreferenceLevel::Workspace, $request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->addFlash('success', $this->translator->trans('preference.saved'));

            return $this->redirectToRoute('admin_settings', [], Response::HTTP_SEE_OTHER);
        }

        $branding = $this->brandingForm($request);
        if ($branding->isSubmitted() && $branding->isValid() && $this->saveBranding($branding, $messages)) {
            $this->addFlash('success', $this->translator->trans('branding.saved'));

            return $this->redirectToRoute('admin_settings', ['_fragment' => 'branding'], Response::HTTP_SEE_OTHER);
        }

        return $this->render('preference/settings.html.twig', [
            'level' => PreferenceLevel::Workspace->value,
            'form' => $form->createView(),
            'branding_form' => $branding->createView(),
            'branding' => $this->branding->current(),
        ], new Response(status: $form->isSubmitted() || $branding->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The workspace's sign-in page as its visitors see it, branding and all, for whoever changes
     * it (the page itself sends a signed-in user home): its form disabled.
     */
    #[Route('/admin/settings/sign-in', name: 'admin_settings_sign_in', methods: ['GET'])]
    public function signInPreview(): Response
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the workspace.');
        }

        return $this->render('security/login.html.twig', ['last_email' => '', 'error' => null, 'takeover' => false, 'preview' => true]);
    }

    /**
     * The colour, a file input and a "Remove" box per file, the note.
     *
     * @return FormInterface<mixed>
     */
    private function brandingForm(Request $request): FormInterface
    {
        $current = $this->branding->current();
        $builder = $this->forms->createNamedBuilder('branding', FormType::class, ['color' => $current->color, 'note' => $current->note])
            ->add('color', NullableColorType::class, ['label' => 'branding.color', 'help' => 'branding.color_help', 'required' => false]);
        foreach (BrandingFile::cases() as $kind) {
            $builder
                ->add($kind->value, FileType::class, [
                    'label' => 'branding.'.$kind->value,
                    'help' => 'branding.'.$kind->value.'_help',
                    'required' => false,
                    'attr' => ['accept' => match ($kind) {
                        BrandingFile::Logo => 'image/svg+xml,image/png',
                        BrandingFile::Favicon => 'image/x-icon,image/vnd.microsoft.icon,image/png,image/svg+xml',
                        BrandingFile::Foreground, BrandingFile::Background => 'image/jpeg,image/png,image/webp',
                    }],
                ])
                ->add('remove_'.$kind->value, CheckboxType::class, ['label' => 'branding.remove', 'required' => false]);
        }

        return $builder
            ->add('note', TextareaType::class, [
                'label' => 'branding.note',
                'help' => 'branding.note_help',
                'required' => false,
                'attr' => ['maxlength' => NoteSetting::MAX_LENGTH, 'rows' => 3],
                'constraints' => [new Length(max: NoteSetting::MAX_LENGTH)],
            ])
            ->getForm()
            ->handleRequest($request);
    }

    /**
     * Saves what the form holds; a file refused leaves its error on its input, and the rest saved.
     *
     * @param FormInterface<mixed> $form
     */
    private function saveBranding(FormInterface $form, MessageTranslator $messages): bool
    {
        $color = $form->get('color')->getData();
        $this->branding->changeColor(\is_string($color) ? $color : null);
        $note = $form->get('note')->getData();
        $this->branding->changeNote(\is_string($note) ? $note : null);

        $saved = true;
        foreach (BrandingFile::cases() as $kind) {
            $file = $form->get($kind->value)->getData();
            try {
                if ($file instanceof UploadedFile) {
                    $this->branding->changeFile($kind, $file->getPathname());
                } elseif (true === $form->get('remove_'.$kind->value)->getData()) {
                    $this->branding->removeFile($kind);
                }
            } catch (InvalidBranding $e) {
                $form->get($kind->value)->addError(new FormError($messages->trans($e->text)));
                $saved = false;
            }
        }

        return $saved;
    }
}
