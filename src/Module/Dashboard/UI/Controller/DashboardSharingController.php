<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardSharing;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Domain\Exception\SharingRefused;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardShare;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whom one shares a dashboard of one's own with: for its owner only, not found by anyone else.
 */
#[Route('/dashboards/mine/{id}/sharing', name: 'dashboard_sharing_', requirements: ['id' => Dashboard::PERSONAL])]
final class DashboardSharingController extends AbstractController
{
    public function __construct(
        private readonly PersonalDashboards $personal,
        private readonly Dashboards $dashboards,
        private readonly DashboardSharing $sharing,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET', 'POST'])]
    public function show(string $id, Request $request): Response
    {
        $dashboard = $this->mineOr404($id);
        $member = $this->forms->createNamedBuilder('share_member')
            ->add('with', EmailType::class, ['label' => 'dashboard.sharing.email', 'help' => 'dashboard.sharing.email_help', 'constraints' => [new NotBlank()]])
            ->getForm()->handleRequest($request);
        $roles = $this->sharing->offeredRoles();
        $role = [] === $roles ? null : $this->forms->createNamedBuilder('share_role')
            ->add('with', ChoiceType::class, ['label' => 'dashboard.sharing.role', 'help' => 'dashboard.sharing.role_help', 'choices' => array_combine($roles, $roles), 'choice_translation_domain' => false, 'placeholder' => 'admin.dashboard.editor.choose', 'constraints' => [new NotBlank()]])
            ->getForm()->handleRequest($request);

        if ($this->shared($member, fn (string $email) => $this->sharing->withMember($dashboard, $email))
            || (null !== $role && $this->shared($role, fn (string $name) => $this->sharing->withRole($dashboard, $name)))) {
            $this->addFlash('success', $this->translator->trans('dashboard.sharing.done'));

            return $this->redirectToRoute('dashboard_sharing_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dashboard/mine/sharing.html.twig', [
            'id' => $id,
            'label' => $this->dashboards->definition($dashboard)->label,
            'shares' => array_map(fn (DashboardShare $share): array => ['with' => $share, 'stop' => $this->stopForm($id, $share->id)->createView()], $this->sharing->of($dashboard)),
            'member' => $member,
            'role' => $role,
        ]);
    }

    #[Route('/{share}/stop', name: 'stop', requirements: ['share' => Dashboard::PERSONAL], methods: ['POST'])]
    public function stop(string $id, string $share, Request $request): Response
    {
        $dashboard = $this->mineOr404($id);
        $form = $this->stopForm($id, $share)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->sharing->stop($dashboard, $share);
            $this->addFlash('success', $this->translator->trans('dashboard.sharing.stopped'));
        }

        return $this->redirectToRoute('dashboard_sharing_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<mixed>   $form
     * @param \Closure(string): void $share
     */
    private function shared(FormInterface $form, \Closure $share): bool
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return false;
        }
        $with = $form->get('with')->getData();
        try {
            $share(\is_string($with) ? $with : '');

            return true;
        } catch (SharingRefused $e) {
            $form->get('with')->addError(new FormError($this->messages->trans($e->reason)));

            return false;
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    private function stopForm(string $id, string $share): FormInterface
    {
        return $this->forms->createNamedBuilder('stop_sharing', FormType::class, null, [
            'action' => $this->generateUrl('dashboard_sharing_stop', ['id' => $id, 'share' => $share]),
        ])->getForm();
    }

    private function mineOr404(string $id): Dashboard
    {
        return $this->personal->find($id) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" of yours.', $id));
    }
}
