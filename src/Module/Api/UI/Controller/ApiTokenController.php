<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Domain\ApiKey;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Api\Domain\OAuth\AllowedApp;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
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
 * A member's personal API tokens (api.tokens; phase 4 of docs/internal/rest-api-plan.md,
 * docs/api.md "Personal tokens"): made with a name, a scope and an expiry, the token shown once
 * (a flash message, read once); revoked; listed with their last use. Their own only. Below them,
 * the applications they allowed to act for them (OAuth 2), each one's permission taken back here.
 */
#[Route('/account/api-tokens', name: 'app_account_api_token')]
final class ApiTokenController extends AbstractController
{
    /** The flash message holding a new token. */
    public const string TOKEN_FLASH = 'api_token';

    private const array EXPIRIES = ['account.api_tokens.expires_days_30' => '30', 'account.api_tokens.expires_days_90' => '90', 'account.api_tokens.expires_days_365' => '365'];

    public function __construct(
        private readonly ApiKeyManager $keys,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly OAuthApps $apps,
    ) {
    }

    #[Route('', name: 's', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $email = $this->member();
        $builder = $this->forms->createNamedBuilder('api_token', FormType::class, ['scope' => ApiKeyScope::Read->value, 'expires' => '90'])
            ->add('name', TextType::class, ['label' => 'account.api_tokens.name', 'help' => 'account.api_tokens.name_help', 'constraints' => [new NotBlank(), new Length(max: ApiKeyManager::NAME_MAX_LENGTH)]])
            ->add('scope', ChoiceType::class, ['label' => 'account.api_tokens.scope', 'choices' => ['account.api_tokens.scopes.read' => ApiKeyScope::Read->value, 'account.api_tokens.scopes.write' => ApiKeyScope::Write->value], 'expanded' => true])
            ->add('expires', ChoiceType::class, ['label' => 'account.api_tokens.expires', 'choices' => self::EXPIRIES]);
        if ($this->access->holds(Permissions::MESSAGES)) {
            $builder->add('messages', CheckboxType::class, ['label' => 'account.api_tokens.messages', 'help' => 'account.api_tokens.messages_help', 'required' => false]);
        }
        $form = $builder->getForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $issued = $this->keys->createPersonal(self::text($form, 'name'), $email, ApiKeyScope::from(self::text($form, 'scope')), (int) self::text($form, 'expires'), $form->has('messages') && true === $form->get('messages')->getData());
                $this->addFlash('success', $this->translator->trans('account.api_tokens.made', ['%name%' => $issued->key->name]));
                $this->addFlash(self::TOKEN_FLASH, $issued->token);

                return $this->redirectToRoute('app_account_api_tokens', [], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        $now = $this->clock->now();

        return $this->render('account/api_tokens.html.twig', [
            'form' => $form,
            'tokens' => array_map(fn (ApiKey $key): array => [
                'key' => $key,
                'status' => $key->status($now)->value,
                'revoke' => $key->isRevoked() ? null : $this->revokeForm($key->id)->createView(),
            ], $this->keys->ownedBy($email)),
            'apps' => array_map(fn (AllowedApp $allowed): array => [
                'allowed' => $allowed,
                'revoke' => $this->appRevokeForm($allowed->client->id)->createView(),
            ], $this->apps->allowedBy($email)),
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/revoke', name: '_revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revoke(string $id, Request $request): Response
    {
        $email = $this->member();
        $key = $this->keys->find($id);
        // Another's token is as no token.
        if (null === $key || $key->owner !== $email) {
            throw $this->createNotFoundException('No such token.');
        }
        $form = $this->revokeForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->keys->revokeOwn($id, $email)) {
            $this->addFlash('success', $this->translator->trans('account.api_tokens.revoked', ['%name%' => $key->name]));
        }

        return $this->redirectToRoute('app_account_api_tokens', [], Response::HTTP_SEE_OTHER);
    }

    /** Takes back the permission given to an application: its tokens for the member revoked. */
    #[Route('/apps/{id}/revoke', name: '_app_revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revokeApp(string $id, Request $request): Response
    {
        $email = $this->member();
        $client = $this->apps->find($id) ?? throw $this->createNotFoundException('No such application.');
        $form = $this->appRevokeForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->apps->revokeFor($email, $id)) {
            $this->addFlash('success', $this->translator->trans('account.api_tokens.app_revoked', ['%name%' => $client->name]));
        }

        return $this->redirectToRoute('app_account_api_tokens', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The member signed in, who must hold api.tokens.
     */
    private function member(): string
    {
        $email = $this->getUser()?->getUserIdentifier();
        if (null === $email || !$this->access->holds(Permissions::API_TOKENS)) {
            throw $this->createAccessDeniedException('No permission to make personal API tokens.');
        }

        return $email;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function revokeForm(string $id): FormInterface
    {
        return $this->forms->createNamedBuilder('revoke_api_token_'.str_replace('-', '', $id), FormType::class, null, [
            'action' => $this->generateUrl('app_account_api_token_revoke', ['id' => $id]),
        ])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function appRevokeForm(string $id): FormInterface
    {
        return $this->forms->createNamedBuilder('revoke_api_app_'.str_replace('-', '', $id), FormType::class, null, [
            'action' => $this->generateUrl('app_account_api_token_app_revoke', ['id' => $id]),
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
