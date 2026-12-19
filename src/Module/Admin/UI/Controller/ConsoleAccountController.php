<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\User\Contract\Dto\Account;
use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\Dto\PasswordReset;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Contract\WelcomeMailInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The installation's accounts on the console (docs/internal/user-creation-plan.md, phase 2): the
 * list, searched and paged; a new account for any workspaces, with its roles in each, and a
 * welcome link or a password given (changed at its first sign-in); a welcome link sent again.
 * Accounts are global, so the system admin sees every one: an address that has an account is
 * said so, and can be added to the workspaces chosen instead.
 *
 * Every creation, addition, link sent again and refusal goes to the system admins' log, never
 * with a password.
 */
#[Route('/console/accounts', name: 'console_account')]
final class ConsoleAccountController extends AbstractController
{
    private const int PAGE_SIZE = 50;

    public function __construct(
        private readonly UserManagerInterface $users,
        private readonly WelcomeMailInterface $welcomeMail,
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
        private readonly AccessSetupInterface $accessSetup,
        private readonly WorkspaceRolesInterface $roles,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly SystemAdminLog $log,
    ) {
    }

    #[Route('', name: 's', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = trim($request->query->getString('q'));
        $page = max(1, $request->query->getInt('page', 1));
        $list = $this->users->accounts($search, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $workspaces = [];
        foreach ($this->workspaces->all() as $workspace) {
            $workspaces[$workspace->id] = $workspace;
        }

        $rows = [];
        foreach ($list->accounts as $account) {
            $rows[] = [
                'account' => $account,
                'workspaces' => array_values(array_filter(array_map(static fn (string $id): ?Workspace => $workspaces[$id] ?? null, $account->workspaceIds))),
                // Only for an account that has not chosen its password yet: the others use
                // "Forgot your password?".
                'welcome_form' => $account->active && $account->passwordChangeRequired ? $this->welcomeForm($account)->createView() : null,
            ];
        }

        return $this->render('console/accounts.html.twig', [
            'rows' => $rows,
            'search' => $search,
            'page' => $page,
            'pages' => max(1, (int) ceil($list->total / self::PAGE_SIZE)),
            'total' => $list->total,
        ]);
    }

    #[Route('/new', name: '_new', methods: ['GET', 'POST'])]
    public function new(Request $request, MessageTranslator $messages): Response
    {
        $workspaces = $this->workspaces->all();
        $form = $this->newForm($workspaces, $request->query->getString('workspace'))->handleRequest($request);
        $taken = false;
        if ($form->isSubmitted() && $form->isValid()) {
            $email = mb_strtolower(trim(self::text($form, 'email')));
            $chosen = $this->chosen($form, $workspaces);
            $existing = $this->users->canonicalEmail($email);
            $addExisting = $form->has('add_existing') && $form->get('add_existing') instanceof SubmitButton && $form->get('add_existing')->isClicked();

            if (null !== $existing && $addExisting) {
                $this->addToWorkspaces($existing, $chosen);
                $this->addFlash('success', $this->translator->trans('console.accounts.added', ['%email%' => $existing, '%count%' => \count($chosen)]));

                return $this->redirectToRoute('console_accounts', ['q' => $existing], Response::HTTP_SEE_OTHER);
            }
            if (null !== $existing) {
                $taken = true;
                $this->log->record('account.created', null, ['email' => $existing], SystemAdminOutcome::Refused, ['reason' => 'user.email_taken']);
                $form->get('email')->addError(new FormError($this->translator->trans('console.accounts.taken')));
            } elseif ('password' === self::text($form, 'mode') && '' === self::password($form)) {
                $form->get('password')->addError(new FormError($this->translator->trans('console.accounts.password_required')));
            } else {
                try {
                    return $this->create($form, $email, $chosen, $request);
                } catch (UserException $e) {
                    $this->log->record('account.created', null, ['email' => $email], SystemAdminOutcome::Refused, ['reason' => $e->text->key]);
                    $form->get('user.password_too_short' === $e->text->key ? 'password' : 'email')->addError(new FormError($messages->trans($e->text)));
                }
            }
        }

        return $this->render('console/account_new.html.twig', [
            'form' => $form->createView(),
            'workspaces' => $workspaces,
            'taken' => $taken,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * A new welcome link for an account that has not chosen its password, in place of the one it
     * had: by email, and shown once.
     */
    #[Route('/welcome', name: '_welcome', methods: ['POST'])]
    public function welcome(Request $request): Response
    {
        $form = $this->welcomeForm(null)->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->redirectToRoute('console_accounts', [], Response::HTTP_SEE_OTHER);
        }
        $email = mb_strtolower(trim(self::text($form, 'email')));
        $account = $this->account($email);
        $link = null === $account ? null : $this->users->requestWelcomeLink($account->email);
        if (null === $account || null === $link) {
            $this->log->record('account.welcome_link_sent', null, ['email' => $email], SystemAdminOutcome::Refused, ['reason' => 'password_chosen']);
            $this->addFlash('error', $this->translator->trans('console.accounts.no_link'));

            return $this->redirectToRoute('console_accounts', ['q' => $email], Response::HTTP_SEE_OTHER);
        }
        $workspace = [] === $account->workspaceIds ? null : $this->workspaces->byId($account->workspaceIds[0]);
        $this->log->record('account.welcome_link_sent', $workspace, ['email' => $account->email]);
        $this->sendLink($link, $workspace, $request);

        return $this->redirectToRoute('console_accounts', ['q' => $account->email], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<mixed>                                   $form
     * @param list<array{workspace: Workspace, roles: list<string>}> $chosen
     */
    private function create(FormInterface $form, string $email, array $chosen, Request $request): Response
    {
        $password = 'password' === self::text($form, 'mode') ? self::password($form) : null;
        $account = $this->users->createAccount(new NewAccount(
            $email,
            self::nullable($form, 'first_name'),
            self::nullable($form, 'last_name'),
            $password,
            array_map(static fn (array $choice): string => $choice['workspace']->id, $chosen),
        ));
        $this->giveRoles($account->email, $chosen);
        $this->log->record('account.created', null, ['email' => $account->email], details: [
            'password' => null === $password ? 'welcome_link' : 'given',
            'workspaces' => array_map(static fn (array $choice): array => ['workspace' => $choice['workspace']->slug, 'roles' => $choice['roles']], $chosen),
        ]);
        $this->addFlash('success', $this->translator->trans('console.accounts.created', ['%email%' => $account->email]));
        if (null !== $account->welcomeLink) {
            $this->sendLink($account->welcomeLink, [] === $chosen ? null : $chosen[0]['workspace'], $request);
        }

        return $this->redirectToRoute('console_accounts', ['q' => $account->email], Response::HTTP_SEE_OTHER);
    }

    /**
     * The link is shown once whatever the email does, for an address that receives no mail; on
     * the host of the account's (first) workspace, the console's for one of none.
     */
    private function sendLink(PasswordReset $link, ?Workspace $workspace, Request $request): void
    {
        $this->addFlash('welcome_link', $this->welcomeMail->link($link, $workspace));
        try {
            $this->welcomeMail->send($link, $workspace, $request->getLocale());
            $this->addFlash('success', $this->translator->trans('console.accounts.link_sent', ['%email%' => $link->email]));
        } catch (MailNotSent) {
            $this->log->record('account.welcome_email', $workspace, ['email' => $link->email], SystemAdminOutcome::Failed);
            $this->addFlash('error', $this->translator->trans('console.accounts.link_not_sent', ['%email%' => $link->email]));
        }
    }

    /**
     * An existing account, made a member of the workspaces chosen, with their roles added to the
     * ones it holds there.
     *
     * @param list<array{workspace: Workspace, roles: list<string>}> $chosen
     */
    private function addToWorkspaces(string $email, array $chosen): void
    {
        foreach ($chosen as $choice) {
            $this->users->addToWorkspace($email, $choice['workspace']->id);
            $this->log->record('member.added', $choice['workspace'], ['email' => $email], details: ['roles' => $choice['roles']]);
        }
        $this->giveRoles($email, $chosen);
    }

    /**
     * @param list<array{workspace: Workspace, roles: list<string>}> $chosen
     */
    private function giveRoles(string $email, array $chosen): void
    {
        foreach ($chosen as $choice) {
            if ([] === $choice['roles']) {
                continue;
            }
            $this->sessions->within($choice['workspace'], function () use ($email, $choice): void {
                // The super admin role exists even where access:sync never ran.
                $this->accessSetup->syncAll();
                $this->roles->setRoles($email, array_values(array_unique([...$this->roles->rolesOf($email), ...$choice['roles']])));
            });
        }
    }

    /**
     * The workspaces ticked, with the roles ticked in each: roles of a workspace not ticked are
     * left out.
     *
     * @param FormInterface<mixed> $form
     * @param list<Workspace>      $workspaces
     *
     * @return list<array{workspace: Workspace, roles: list<string>}>
     */
    private function chosen(FormInterface $form, array $workspaces): array
    {
        $chosen = [];
        foreach ($workspaces as $workspace) {
            $field = $form->get(self::field($workspace));
            if (true !== $field->get('member')->getData()) {
                continue;
            }
            $roles = $field->get('roles')->getData();
            $chosen[] = [
                'workspace' => $workspace,
                'roles' => array_values(array_filter(\is_array($roles) ? $roles : [], \is_string(...))),
            ];
        }

        return $chosen;
    }

    /**
     * The form of a new account: one group per workspace, its box and its roles (read in its
     * session, its RBAC tables). The workspace named in the address comes ticked.
     *
     * @param list<Workspace> $workspaces
     *
     * @return FormInterface<mixed>
     */
    private function newForm(array $workspaces, string $preselected): FormInterface
    {
        $data = ['mode' => 'link'];
        foreach ($workspaces as $workspace) {
            $data[self::field($workspace)] = ['member' => $workspace->slug === $preselected, 'roles' => []];
        }
        $builder = $this->forms->createNamedBuilder('new_account', FormType::class, $data, [
            'action' => $this->generateUrl('console_account_new', '' === $preselected ? [] : ['workspace' => $preselected]),
        ])
            ->add('email', EmailType::class, ['label' => 'admin.members.email'])
            ->add('first_name', TextType::class, ['label' => 'console.accounts.first_name', 'required' => false])
            ->add('last_name', TextType::class, ['label' => 'console.accounts.last_name', 'required' => false])
            ->add('mode', ChoiceType::class, [
                'label' => 'console.accounts.mode',
                'expanded' => true,
                'choices' => ['console.accounts.mode_link' => 'link', 'console.accounts.mode_password' => 'password'],
            ])
            ->add('password', PasswordType::class, [
                'label' => 'console.accounts.password',
                'help' => 'console.accounts.password_help',
                'required' => false,
                'always_empty' => false,
                'attr' => ['autocomplete' => 'new-password', 'data-password-generator-target' => 'input'],
            ]);
        foreach ($workspaces as $workspace) {
            $roles = array_keys($this->sessions->within($workspace, $this->roles->roles(...)));
            $builder->add(self::field($workspace), FormType::class, ['label' => false])
                ->get(self::field($workspace))
                ->add('member', CheckboxType::class, ['label' => $workspace->name, 'required' => false, 'translation_domain' => false])
                ->add('roles', ChoiceType::class, [
                    'label' => 'console.accounts.roles',
                    'multiple' => true,
                    'expanded' => true,
                    'required' => false,
                    'choices' => array_combine($roles, $roles),
                    'choice_translation_domain' => false,
                ]);
        }
        $builder->add('create', SubmitType::class, ['label' => 'console.accounts.create'])
            ->add('add_existing', SubmitType::class, ['label' => 'console.accounts.add_existing']);

        return $builder->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function welcomeForm(?Account $account): FormInterface
    {
        return $this->forms->createNamedBuilder('welcome_link', FormType::class, null === $account ? null : ['email' => $account->email], [
            'action' => $this->generateUrl('console_account_welcome'),
        ])->add('email', HiddenType::class)->getForm();
    }

    private function account(string $email): ?Account
    {
        foreach ($this->users->accounts($email, 0, 10)->accounts as $account) {
            if ($account->email === $email) {
                return $account;
            }
        }

        return null;
    }

    private static function field(Workspace $workspace): string
    {
        return 'ws_'.str_replace('-', '_', $workspace->slug);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? trim($value) : '';
    }

    /**
     * The password as typed: spaces are part of it.
     *
     * @param FormInterface<mixed> $form
     */
    private static function password(FormInterface $form): string
    {
        $value = $form->get('password')->getData();

        return \is_string($value) ? $value : '';
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function nullable(FormInterface $form, string $child): ?string
    {
        $value = self::text($form, $child);

        return '' === $value ? null : $value;
    }
}
