<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Application\OAuth\OAuthApps;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The applications members may allow to act for them (admin.api, OAuth 2, docs/api.md): turned
 * on or off for the workspace, registered by hand (a secret shown once, for a confidential
 * one), listed with how they came and their last use, revoked. And the MCP server (docs/mcp.md),
 * turned on or off.
 */
#[Route('/admin/api-apps', name: 'admin_api_app_')]
final class OAuthAppAdminController extends AbstractController
{
    /** The flash message holding a new application's client_id and secret. */
    public const string CREDENTIALS_FLASH = 'api_app_credentials';

    public function __construct(
        private readonly OAuthApps $apps,
        private readonly McpSwitch $mcp,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessAllowed();
        // A portal's application signs a portal's people in, the workspace's own one without asking
        // them: offered to whoever also manages the portal (admin.portal).
        $managesPortal = $this->access->holds(Permissions::PORTAL);
        $portals = $managesPortal ? $this->apps->portalObjects() : [];
        $portalRoles = $managesPortal ? $this->apps->portalRoles() : [];
        // Only the members to choose: why, said under the field, rather than a list that looks short.
        $portalHelp = match (true) {
            !$managesPortal => 'admin.api_app.portal_object_no_permission',
            [] === $portals => 'admin.api_app.portal_object_none',
            default => 'admin.api_app.portal_object_help',
        };
        $form = $this->forms->createNamedBuilder('api_app', FormType::class)
            ->add('name', TextType::class, ['label' => 'admin.api_app.name', 'help' => 'admin.api_app.name_help', 'constraints' => [new NotBlank(), new Length(max: OAuthApps::NAME_MAX_LENGTH)]])
            ->add('redirect_uris', TextareaType::class, ['label' => 'admin.api_app.redirect_uris', 'help' => 'admin.api_app.redirect_uris_help', 'constraints' => [new NotBlank()]])
            ->add('confidential', CheckboxType::class, ['label' => 'admin.api_app.confidential', 'help' => 'admin.api_app.confidential_help', 'required' => false])
            ->add('portal_object', ChoiceType::class, [
                'label' => 'admin.api_app.portal_object',
                'help' => $portalHelp,
                'help_html' => true,
                'help_translation_parameters' => ['%objects%' => $this->generateUrl('admin_index')],
                'choices' => array_flip($portals),
                'placeholder' => 'admin.api_app.members',
                'required' => false,
                'disabled' => [] === $portals,
            ])
            ->add('portal_roles', ChoiceType::class, [
                'label' => 'admin.api_app.portal_roles',
                'help' => 'admin.api_app.portal_roles_help',
                // By name: descriptions may repeat, and would fold two roles into one box.
                'choices' => array_keys($portalRoles),
                'choice_label' => static fn (string $name): string => self::roleLabel($name, $portalRoles),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'disabled' => [] === $portals || [] === $portalRoles,
            ])
            // Only a super admin, who could grant every portal role (OAuthApps::register()).
            ->add('first_party', CheckboxType::class, ['label' => 'admin.api_app.first_party', 'help' => 'admin.api_app.first_party_help', 'required' => false, 'disabled' => [] === $portals || !$this->access->canGrant(Permissions::SUPER_ADMIN_ROLE)])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $uris = $form->get('redirect_uris')->getData();
            $uris = array_values(array_filter(array_map(trim(...), preg_split('/\R/', \is_string($uris) ? $uris : '') ?: []), static fn (string $uri): bool => '' !== $uri));
            $name = $form->get('name')->getData();
            $portal = $form->get('portal_object')->getData();
            try {
                $registered = $this->apps->register(
                    \is_string($name) ? $name : '',
                    $uris,
                    true === $form->get('confidential')->getData(),
                    (string) $this->getUser()?->getUserIdentifier(),
                    \is_string($portal) && '' !== $portal ? $portal : null,
                    true === $form->get('first_party')->getData(),
                    \is_string($portal) && '' !== $portal ? self::strings($form->get('portal_roles')->getData()) : [],
                );
                $this->addFlash('success', $this->translator->trans('admin.api_app.made', ['%name%' => $registered->client->name]));
                $this->addFlash(self::CREDENTIALS_FLASH, ['client_id' => $registered->client->clientId, 'secret' => $registered->secret]);

                return $this->redirectToRoute('admin_api_app_index', [], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('admin/api_apps.html.twig', [
            'form' => $form,
            'enabled' => $this->apps->enabled(),
            'toggle' => $this->toggleForm()->createView(),
            'mcp_enabled' => $this->mcp->enabled(),
            'mcp_toggle' => $this->mcpToggleForm()->createView(),
            'apps' => array_map(fn ($client): array => [
                'client' => $client,
                'revoke' => $client->isRevoked() ? null : $this->revokeForm($client->id)->createView(),
                // Who of its portal may use it: changed by whoever manages the portal.
                // The workspace's own one: a super admin's, as registering it (OAuthApps::keepToRoles()).
                'roles' => $client->isRevoked() || !$client->isPortal() || !$managesPortal || [] === $portalRoles || ($client->firstParty && !$this->access->canGrant(Permissions::SUPER_ADMIN_ROLE)) ? null : $this->rolesForm($client->id, $client->portalRoles, $portalRoles)->createView(),
                'missing_roles' => array_values(array_diff($client->portalRoles, array_keys($this->apps->portalRoles()))),
            ], $this->apps->clients()),
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/toggle', name: 'toggle', methods: ['POST'])]
    public function toggle(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->toggleForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $enabled = !$this->apps->enabled();
            $this->apps->enable($enabled);
            $this->addFlash('success', $this->translator->trans($enabled ? 'admin.api_app.turned_on' : 'admin.api_app.turned_off'));
        }

        return $this->redirectToRoute('admin_api_app_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/mcp', name: 'mcp', methods: ['POST'])]
    public function mcp(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->mcpToggleForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $enabled = !$this->mcp->enabled();
            $this->mcp->enable($enabled);
            $this->addFlash('success', $this->translator->trans($enabled ? 'admin.api_app.mcp_turned_on' : 'admin.api_app.mcp_turned_off'));
        }

        return $this->redirectToRoute('admin_api_app_index', ['_fragment' => 'mcp'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/roles', name: 'roles', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function roles(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        if (!$this->access->holds(Permissions::PORTAL)) {
            throw $this->createAccessDeniedException('A portal\'s application needs the admin.portal permission too.');
        }
        $client = $this->apps->find($id) ?? throw $this->createNotFoundException('No such application.');
        $form = $this->rolesForm($id, $client->portalRoles, $this->apps->portalRoles())->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->apps->keepToRoles($id, self::strings($form->get('portal_roles')->getData()), true === $form->get('everyone')->getData());
                $this->addFlash('success', $this->translator->trans('admin.api_app.roles_saved', ['%name%' => $client->name]));
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->redirectToRoute('admin_api_app_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/revoke', name: 'revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revoke(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $client = $this->apps->find($id) ?? throw $this->createNotFoundException('No such application.');
        $form = $this->revokeForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->apps->revoke($id)) {
            $this->addFlash('success', $this->translator->trans('admin.api_app.revoked', ['%name%' => $client->name]));
        }

        return $this->redirectToRoute('admin_api_app_index', [], Response::HTTP_SEE_OTHER);
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->holds(Permissions::API)) {
            throw $this->createAccessDeniedException('No permission to manage the applications.');
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    private function toggleForm(): FormInterface
    {
        return $this->forms->createNamedBuilder('toggle_api_apps', FormType::class, null, [
            'action' => $this->generateUrl('admin_api_app_toggle'),
        ])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function mcpToggleForm(): FormInterface
    {
        return $this->forms->createNamedBuilder('toggle_mcp', FormType::class, null, [
            'action' => $this->generateUrl('admin_api_app_mcp'),
        ])->getForm();
    }

    /**
     * @param list<string>          $current
     * @param array<string, string> $roles   name => description
     *
     * @return FormInterface<mixed>
     */
    private function rolesForm(string $id, array $current, array $roles): FormInterface
    {
        return $this->forms->createNamedBuilder('api_app_roles_'.str_replace('-', '', $id), FormType::class, ['portal_roles' => array_values(array_intersect($current, array_keys($roles))), 'everyone' => [] === $current], [
            'action' => $this->generateUrl('admin_api_app_roles', ['id' => $id]),
        ])->add('portal_roles', ChoiceType::class, [
            'label' => 'admin.api_app.portal_roles',
            'choices' => array_keys($roles),
            'choice_label' => static fn (string $name): string => self::roleLabel($name, $roles),
            'multiple' => true,
            'expanded' => true,
            'required' => false,
        ])->add('everyone', CheckboxType::class, [
            // Said so, rather than read from no box ticked: a slip must not open it to all.
            'label' => 'admin.api_app.everyone',
            'required' => false,
        ])->getForm();
    }

    /**
     * A role's box: its description, and its name when they differ (two may share one).
     *
     * @param array<string, string> $roles name => description
     */
    private static function roleLabel(string $name, array $roles): string
    {
        $description = $roles[$name] ?? $name;

        return $description === $name ? $name : \sprintf('%s (%s)', $description, $name);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(\is_array($values) ? $values : [], is_string(...)));
    }

    /**
     * @return FormInterface<mixed>
     */
    private function revokeForm(string $id): FormInterface
    {
        return $this->forms->createNamedBuilder('revoke_api_app_'.str_replace('-', '', $id), FormType::class, null, [
            'action' => $this->generateUrl('admin_api_app_revoke', ['id' => $id]),
        ])->getForm();
    }
}
