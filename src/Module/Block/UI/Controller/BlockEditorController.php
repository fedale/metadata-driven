<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\ActingRoleInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\BlockCheck;
use App\Module\Block\Application\BlockTargets;
use App\Module\Block\Application\BlockUses;
use App\Module\Block\Application\BlockYaml;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Application\PlaceableBlocks;
use App\Module\Block\Application\TextBlock;
use App\Module\Block\Application\TileBlock;
use App\Module\Block\Application\WorkspaceBlocks;
use App\Module\Block\Contract\BlockTilesInterface;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\BlockType;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The blocks a workspace makes for itself (docs/admin.md, "Blocks"): each a YAML, checked against the
 * pages and the roles there are when it is saved. Where they go is the layout's (BlockAdminController).
 */
#[Route('/admin/blocks', name: 'admin_block_')]
final class BlockEditorController extends AbstractController
{
    /** What a new one starts from, by type. */
    private const array STARTS = [
        BlockType::Menu->value => <<<'YAML'
            type: menu
            label: Useful links
            items:
              - { page: records }
              - { url: 'https://example.com/help', label: Help }

            YAML,
        BlockType::Text->value => <<<'YAML'
            type: text
            label: Welcome
            text: |
              **Welcome!** Ask the office before you delete anything.

            YAML,
        // Of the first dashboard there is, once there is one (start()).
        BlockType::Tile->value => <<<'YAML'
            type: tile
            label: A tile
            dashboard: sales
            tile: Open deals

            YAML,
    ];

    private const string EXAMPLE = <<<'YAML'
        type: menu
        label: Sales
        # visible_to: [ROLE_SALES, admin.members]   # optional: whoever holds one of them; every member when omitted
        # folds: true                               # optional: folded under its label, but on its own pages
        items:
          - { object: deal }                        # its label, unless you give another
          - { view: deal.won, label: Won }          # a grid view: <object>.<view>
          - { form: order }
          - { dashboard: sales }
          - { page: members, visible_to: [admin.members] }
          - { url: 'https://example.com/help', label: Help }

        # or a text, in Markdown:
        # type: text
        # label: Welcome
        # text: |
        #   **Welcome!** See the [guide](https://example.com/guide).
        #
        #   {block:sales_menu}                    # another block, on a line of its own

        # or a tile of a dashboard, by its title:
        # type: tile
        # label: Open deals
        # dashboard: sales
        # tile: Open deals
        YAML;

    public function __construct(
        private readonly BlockAdministration $administration,
        private readonly BlockTargets $targets,
        private readonly BlockTilesInterface $tiles,
        private readonly PlaceableBlocks $placeable,
        private readonly BlockUses $uses,
        private readonly BlockCheck $check,
        private readonly WorkspaceBlocks $blocks,
        private readonly ActingRoleInterface $actingRole,
        private readonly Layouts $layouts,
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly MessageTranslator $messages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[MapQueryParameter] string $type = 'menu'): Response
    {
        $this->denyUnlessAdministrator();
        $start = $this->start(BlockType::tryFrom($type) ?? throw $this->createNotFoundException('Unknown type of block.'));
        $form = $this->form($start, true)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $name = self::text($form, 'name');
            if ($this->saved($form, function () use ($name, $form): void {
                $this->administration->create($name, self::text($form, 'definition'));
            })) {
                $this->addFlash('success', $this->translator->trans('admin.blocks.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_block_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('admin/block_edit.html.twig', ['block' => null, 'form' => $form, 'type' => $type] + $this->offered());
    }

    /**
     * The block being written, for its visual editor: checked as on save and not saved, as its reader
     * meets it or, with "role", as a member of that role alone would.
     */
    #[Route('/preview', name: 'preview', methods: ['POST'])]
    public function preview(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $role = $request->request->getString('role');
        if ('' !== $role && !\array_key_exists($role, $this->roles->roles())) {
            throw $this->createNotFoundException(\sprintf('There is no role "%s".', $role));
        }
        try {
            $definition = $this->check->verified($request->request->getString('definition'));
        } catch (InvalidBlock $e) {
            return $this->render('admin/_block_preview.html.twig', ['problems' => $this->messages->transAll($e->problems)], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        $show = fn () => $this->blocks->preview($definition);

        $block = '' === $role ? $show() : $this->actingRole->actAs($role, $show);

        return $this->render('admin/_block_preview.html.twig', [
            'problems' => [],
            'block' => $block,
            // A tile's content is read by the browser, apart: as the admin, whatever the role.
            'own_figures' => '' !== $role && ($block instanceof TileBlock || ($block instanceof TextBlock && $block->hasTile())),
            'items' => \count($definition->items),
        ]);
    }

    // After the pages of BlockAdminController, whose names no block may have.
    #[Route('/{name}', name: 'edit', requirements: ['name' => Block::NAME], methods: ['GET', 'POST'], priority: -1)]
    public function edit(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $block = $this->blockOr404($name);
        $form = $this->form($block->source)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->saved($form, fn () => $this->administration->update($block, self::text($form, 'definition')))) {
            $this->addFlash('success', $this->translator->trans('admin.blocks.block_saved'));

            return $this->redirectToRoute('admin_block_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/block_edit.html.twig', [
            'block' => $block,
            'form' => $form,
            'places' => $this->layouts->placesOf($block->id),
            'uses' => $this->messages->transAll($this->uses->of($name)),
            'delete_form' => $this->deleteForm($name)->createView(),
        ] + $this->offered($name));
    }

    #[Route('/{name}/delete', name: 'delete', requirements: ['name' => Block::NAME], methods: ['POST'])]
    public function delete(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $block = $this->blockOr404($name);
        $form = $this->deleteForm($name)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->administration->delete($block);
            } catch (InvalidBlock $e) {
                foreach ($this->messages->transAll($e->problems) as $problem) {
                    $this->addFlash('error', $problem);
                }

                return $this->redirectToRoute('admin_block_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
            }
            $this->addFlash('success', $this->translator->trans('admin.blocks.deleted', ['%name%' => $name]));
        }

        return $this->redirectToRoute('admin_block_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * What a block may name, for whoever writes it.
     *
     * @param string|null $name the block's; null for a new one
     *
     * @return array{tiles: array<string, array{label: string, tiles: list<string>}>, placeable: array<string, string>, targets: array<string, array<string, string>>, holdable: array<string, string|null>, roles: list<string>, catalogue: array<string, mixed>, example: string}
     */
    private function offered(?string $name = null): array
    {
        $targets = [];
        foreach (TargetKind::cases() as $kind) {
            if ([] !== $names = $this->targets->names($kind)) {
                $targets[$kind->value] = $names;
            }
        }

        $tiles = $this->tiles->all();
        $placeable = $this->placeable->inText($name);
        $roles = $this->roles->roles();
        $permissions = $this->roles->permissions();

        return [
            'targets' => $targets,
            'tiles' => $tiles,
            'placeable' => $placeable,
            'holdable' => $roles + $permissions,
            'roles' => array_keys($roles),
            'catalogue' => [
                // Maps even when empty: a list would be read as an array by the editor.
                'targets' => (object) $targets,
                'tiles' => (object) $tiles,
                'blocks' => (object) $placeable,
                'roles' => (object) $roles,
                'permissions' => (object) $permissions,
                'maxItems' => BlockYaml::MAX_ITEMS,
                'maxLabel' => BlockYaml::MAX_LABEL_LENGTH,
                'maxText' => BlockYaml::MAX_TEXT_LENGTH,
                'maxAddress' => BlockYaml::MAX_ADDRESS_LENGTH,
            ],
            'example' => self::EXAMPLE,
        ];
    }

    /** A tile's names one there is, for the preview to have something to show. */
    private function start(BlockType $type): string
    {
        $tiles = BlockType::Tile === $type ? $this->tiles->all() : [];
        $dashboard = array_key_first($tiles);
        $tile = $tiles[$dashboard]['tiles'][0] ?? null;

        return null === $tile ? self::STARTS[$type->value] : BlockYaml::dump(['type' => $type->value, 'label' => $tile, 'dashboard' => $dashboard, 'tile' => $tile]);
    }

    /**
     * @param bool $named whether to ask its name, set at creation only
     *
     * @return FormInterface<mixed>
     */
    private function form(string $source, bool $named = false): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('block', FormType::class, ['definition' => $source]);
        if ($named) {
            $builder->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.blocks.name_help']);
        }

        return $builder
            ->add('definition', TextareaType::class, [
                'label' => 'admin.form.definition',
                'attr' => ['rows' => 20, 'class' => 'md-code-input', 'spellcheck' => 'false'],
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(string $name): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_block', FormType::class, null, ['action' => $this->generateUrl('admin_block_delete', ['name' => $name])])->getForm();
    }

    /**
     * Whether it could be saved; otherwise the form has the errors.
     *
     * @param FormInterface<mixed> $form
     * @param \Closure(): void     $save
     */
    private function saved(FormInterface $form, \Closure $save): bool
    {
        try {
            $save();

            return true;
        } catch (InvalidBlock $e) {
            $input = $form->get($e->ofName ? 'name' : 'definition');
            foreach ($e->problems as $problem) {
                $input->addError(new FormError($this->messages->trans($problem)));
            }
        }

        return false;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }

    private function blockOr404(string $name): Block
    {
        return $this->administration->find($name) ?? throw $this->createNotFoundException(\sprintf('There is no block "%s".', $name));
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to make blocks.');
        }
    }
}
