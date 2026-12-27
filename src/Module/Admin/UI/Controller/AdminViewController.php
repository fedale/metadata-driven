<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The views of every object in one list. Each is written on the pages of its object
 * (AdminController), which come back here when opened from here ("list").
 */
#[Route('/admin/views', name: 'admin_view_')]
final class AdminViewController extends AbstractController
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly FormFactoryInterface $forms,
        private readonly AccessCheckerInterface $access,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();
        $rows = [];
        foreach ($this->objects() as $object) {
            foreach ($object->views as $view) {
                $rows[] = ['object' => $object, 'view' => $view];
            }
        }

        return $this->render('admin/views.html.twig', ['rows' => $rows, 'kinds' => ViewKind::cases()]);
    }

    /**
     * What a view is of and its type, then its definition on the object's page of a new view.
     *
     * @param string $object the one to choose at first, when its view changes type
     */
    #[Route('/new', name: 'start', methods: ['GET'])]
    public function new(Request $request, #[MapQueryParameter] string $object = ''): Response
    {
        $this->denyUnlessAdministrator();
        $names = [];
        foreach ($this->objects() as $one) {
            // Two objects may have the same label.
            $names[\sprintf('%s (%s)', $one->labelPlural, $one->name)] = $one->name;
        }
        $form = $this->forms->createNamedBuilder('view_start', FormType::class, ['object' => \in_array($object, $names, true) ? $object : null, 'kind' => ViewKind::Grid], ['method' => 'GET', 'csrf_protection' => false])
            ->add('object', ChoiceType::class, [
                'label' => 'admin.object_heading',
                'choices' => $names,
                'choice_translation_domain' => false,
                'placeholder' => 'admin.view.choose_object',
                'constraints' => [new NotNull()],
            ])
            ->add('kind', EnumType::class, [
                'label' => 'admin.view.type',
                'class' => ViewKind::class,
                'expanded' => true,
                'choice_label' => static fn (ViewKind $kind): string => 'admin.view.start.'.$kind->value,
                'constraints' => [new NotNull()],
            ])
            ->getForm()
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $kind = $form->get('kind')->getData();
            \assert($kind instanceof ViewKind);

            return $this->redirectToRoute('admin_view_new', ['object' => $form->get('object')->getData(), 'kind' => $kind->value, 'list' => 1], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/view_start.html.twig', ['form' => $form, 'objects' => $names]);
    }

    /**
     * @return list<ObjectDefinitionDto> by label
     */
    private function objects(): array
    {
        $objects = $this->metadata->allObjects();
        usort($objects, static fn (ObjectDefinitionDto $a, ObjectDefinitionDto $b): int => [mb_strtolower($a->labelPlural), $a->name] <=> [mb_strtolower($b->labelPlural), $b->name]);

        return $objects;
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the views.');
        }
    }
}
