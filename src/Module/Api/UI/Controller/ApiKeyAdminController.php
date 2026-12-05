<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Api\Application\ApiKeyManager;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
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
 * The workspace's API keys (admin.api, docs/api.md): made with a name, a role the maker may give
 * and an expiry, the token shown once (a flash message, read once); revoked; listed with their
 * last use.
 */
#[Route('/admin/api-keys', name: 'admin_api_key_')]
final class ApiKeyAdminController extends AbstractController
{
    /** The flash message holding a new key's token. */
    public const string TOKEN_FLASH = 'api_key_token';

    private const array EXPIRIES = ['admin.api_key.expires_never' => '', 'admin.api_key.expires_days_30' => '30', 'admin.api_key.expires_days_90' => '90', 'admin.api_key.expires_days_365' => '365'];

    public function __construct(
        private readonly ApiKeyManager $keys,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $email = $this->getUser()?->getUserIdentifier();
        $roles = array_keys($this->keys->rolesGivableBy($email ?? ''));
        $form = $this->forms->createNamedBuilder('api_key', FormType::class)
            ->add('name', TextType::class, ['label' => 'admin.api_key.name', 'help' => 'admin.api_key.name_help', 'constraints' => [new NotBlank(), new Length(max: ApiKeyManager::NAME_MAX_LENGTH)]])
            ->add('role', ChoiceType::class, ['label' => 'admin.api_key.role', 'help' => 'admin.api_key.role_help', 'choices' => array_combine($roles, $roles), 'placeholder' => '', 'constraints' => [new NotBlank()], 'choice_translation_domain' => false])
            ->add('expires', ChoiceType::class, ['label' => 'admin.api_key.expires', 'choices' => self::EXPIRIES, 'required' => false, 'placeholder' => false])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $expires = self::text($form, 'expires');
            try {
                $issued = $this->keys->create(self::text($form, 'name'), self::text($form, 'role'), '' === $expires ? null : (int) $expires, $email);
                $this->addFlash('success', $this->translator->trans('admin.api_key.made', ['%name%' => $issued->key->name]));
                $this->addFlash(self::TOKEN_FLASH, $issued->token);

                return $this->redirectToRoute('admin_api_key_index', [], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        $now = $this->clock->now();

        return $this->render('admin/api_keys.html.twig', [
            'form' => $form,
            'keys' => array_map(fn ($key): array => [
                'key' => $key,
                'status' => $key->status($now)->value,
                'revoke' => $key->isRevoked() ? null : $this->revokeForm($key->id)->createView(),
            ], $this->keys->all()),
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/revoke', name: 'revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revoke(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $key = $this->keys->find($id) ?? throw $this->createNotFoundException('No such API key.');
        $form = $this->revokeForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->keys->revoke($id)) {
            $this->addFlash('success', $this->translator->trans('admin.api_key.revoked', ['%name%' => $key->name]));
        }

        return $this->redirectToRoute('admin_api_key_index', [], Response::HTTP_SEE_OTHER);
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->holds(Permissions::API)) {
            throw $this->createAccessDeniedException('No permission to manage the API keys.');
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    private function revokeForm(string $id): FormInterface
    {
        return $this->forms->createNamedBuilder('revoke_api_key_'.str_replace('-', '', $id), FormType::class, null, [
            'action' => $this->generateUrl('admin_api_key_revoke', ['id' => $id]),
        ])->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $name): string
    {
        $value = $form->get($name)->getData();

        return \is_string($value) ? $value : '';
    }
}
