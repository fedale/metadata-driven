<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Application\Branding\NoteSetting;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\Dto\Branding;
use App\Module\Preference\Contract\HeaderHeight;
use App\Module\Preference\Contract\LayoutWidth;
use App\Module\Preference\Contract\PageStyle;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Shared\Message\MessageTranslator;
use Fedale\GridviewBundle\Form\Control\NullableColorType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The workspace's settings, for whoever holds admin.settings: its theme, its language and its
 * formats, the defaults of its members and of its pages before signing in; its branding; and its
 * layout (the pages' width, the header's height). A page each, under Settings in the admin's
 * sidebar: General, Branding, Layout.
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

    /**
     * General: the appearance (theme, language) and the formats, the first of the settings' pages.
     */
    #[Route('/admin/settings', name: 'admin_settings', methods: ['GET', 'POST'])]
    public function show(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->form->handle(PreferenceLevel::Workspace, $request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->addFlash('success', $this->translator->trans('preference.saved'));

            return $this->redirectToRoute('admin_settings', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('preference/settings.html.twig', [
            'level' => PreferenceLevel::Workspace->value,
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The style, the colour, the logo, the pictures of the sign-in page, the favicon, the note.
     */
    #[Route('/admin/settings/branding', name: 'admin_settings_branding', methods: ['GET', 'POST'])]
    public function branding(Request $request, MessageTranslator $messages): Response
    {
        $this->denyUnlessAllowed();
        $branding = $this->brandingForm($request);
        if ($branding->isSubmitted() && $branding->isValid() && $this->saveBranding($branding, $messages)) {
            $this->addFlash('success', $this->translator->trans('branding.saved'));

            return $this->redirectToRoute('admin_settings_branding', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/settings_branding.html.twig', [
            'branding_form' => $branding->createView(),
        ], new Response(status: $branding->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The pages' width, the header's height, from how many objects the Records pages search.
     */
    #[Route('/admin/settings/layout', name: 'admin_settings_layout', methods: ['GET', 'POST'])]
    public function layout(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $layout = $this->layoutForm($request);
        if ($layout->isSubmitted() && $layout->isValid()) {
            $width = $layout->get('width')->getData();
            $height = $layout->get('header_height')->getData();
            $this->branding->changeLayout($width instanceof LayoutWidth ? $width : null, $height instanceof HeaderHeight ? $height : null);
            $threshold = $layout->get('search_threshold')->getData();
            $this->branding->changeSearchThreshold(\is_int($threshold) ? $threshold : null);
            $this->addFlash('success', $this->translator->trans('layout.saved'));

            return $this->redirectToRoute('admin_settings_layout', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/settings_layout.html.twig', [
            'layout_form' => $layout->createView(),
        ], new Response(status: $layout->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The workspace's sign-in page as its visitors see it, branding and all, for whoever changes
     * it (the page itself sends a signed-in user home): its form disabled.
     */
    #[Route('/admin/settings/sign-in', name: 'admin_settings_sign_in', methods: ['GET'])]
    public function signInPreview(): Response
    {
        $this->denyUnlessAllowed();

        return $this->render('security/login.html.twig', ['last_email' => '', 'error' => null, 'takeover' => false, 'preview' => true]);
    }

    /**
     * The pages' width and the header's height, each a choice among presets (the standard one when
     * the workspace chose none), the pixels in their labels; from how many objects (or forms) the
     * Records pages show a search box.
     *
     * @return FormInterface<mixed>
     */
    private function layoutForm(Request $request): FormInterface
    {
        $current = $this->branding->current();

        return $this->forms->createNamedBuilder('layout', FormType::class, [
            'width' => $current->layoutWidth ?? LayoutWidth::Standard,
            'header_height' => $current->headerHeight ?? HeaderHeight::Standard,
            'search_threshold' => $current->searchThreshold(),
        ])
            ->add('width', EnumType::class, [
                'class' => LayoutWidth::class,
                'label' => 'layout.width',
                'help' => 'layout.width_help',
                'choice_label' => static fn (LayoutWidth $width): TranslatableMessage => new TranslatableMessage('layout.width_choice.'.$width->value, ['%pixels%' => $width->pixels()]),
            ])
            ->add('header_height', EnumType::class, [
                'class' => HeaderHeight::class,
                'label' => 'layout.header_height',
                'help' => 'layout.header_height_help',
                'choice_label' => static fn (HeaderHeight $height): TranslatableMessage => new TranslatableMessage('layout.header_height_choice.'.$height->value, ['%pixels%' => $height->pixels()]),
            ])
            // Empty: the default again.
            ->add('search_threshold', IntegerType::class, [
                'label' => 'layout.search_threshold',
                'help' => 'layout.search_threshold_help',
                'help_translation_parameters' => ['%default%' => Branding::DEFAULT_SEARCH_THRESHOLD],
                'required' => false,
                'attr' => ['min' => 0, 'max' => Branding::MAX_SEARCH_THRESHOLD, 'placeholder' => Branding::DEFAULT_SEARCH_THRESHOLD],
                'constraints' => [new Assert\Range(min: 0, max: Branding::MAX_SEARCH_THRESHOLD)],
            ])
            ->getForm()
            ->handleRequest($request);
    }

    /**
     * The style (the standard one when the workspace chose none), the colour, a file input and a
     * "Remove" box per file, the note.
     *
     * @return FormInterface<mixed>
     */
    private function brandingForm(Request $request): FormInterface
    {
        $current = $this->branding->current();
        $builder = $this->forms->createNamedBuilder('branding', FormType::class, ['style' => $current->style ?? PageStyle::Standard, 'color' => $current->color, 'note' => $current->note])
            ->add('style', EnumType::class, [
                'class' => PageStyle::class,
                'label' => 'branding.style',
                'help' => 'branding.style_help',
                'choice_label' => static fn (PageStyle $style): string => 'branding.style_choice.'.$style->value,
            ])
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
        $style = $form->get('style')->getData();
        $this->branding->changeStyle($style instanceof PageStyle ? $style : null);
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

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the workspace.');
        }
    }
}
