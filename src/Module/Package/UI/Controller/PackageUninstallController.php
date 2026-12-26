<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\Uninstall\PackageUninstaller;
use App\Module\Package\Application\Uninstall\PreviewOutdated;
use App\Module\Package\Application\Uninstall\UninstallReport;
use App\Module\Package\Domain\Exception\OperationCancelled;
use App\Module\Package\Domain\Exception\UninstallRefused;
use App\Module\Package\UI\LongRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Uninstalls a package from the admin: what goes with it, then its name typed back. For the
 * workspace's super admins only: whoever holds admin.metadata installs, which adds; this deletes
 * the records of others.
 */
final class PackageUninstallController extends AbstractController
{
    public function __construct(
        private readonly PackageUninstaller $uninstaller,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly OperationMonitor $monitor,
    ) {
    }

    /**
     * The package is in the query of the form's address too: a wrong name shows the page again.
     */
    #[Route('/admin/packages/uninstall', name: 'admin_package_uninstall', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->access->holds(Permissions::SUPER_ADMIN_ROLE)) {
            throw $this->createAccessDeniedException('Only a super admin of the workspace uninstalls a package.');
        }
        $package = $request->query->getString('package');
        if (1 !== preg_match('~^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$~D', $package)) {
            throw $this->createNotFoundException('Name a package: vendor/name.');
        }
        $form = $this->form('')->handleRequest($request);
        if ($form->isSubmitted() && $package !== $form->get('name')->getData()) {
            $form->get('name')->addError(new FormError($this->translator->trans('admin.package_admin.uninstall.wrong_name', ['%name%' => $package])));
        }
        $confirmed = $form->isSubmitted() && $form->isValid();

        $report = null;
        $reasons = [];
        $outdated = false;
        LongRequest::releaseSession($request);
        $this->monitor->begin($this->getUser()?->getUserIdentifier() ?? '', OperationMonitor::COUNTING);
        try {
            if ($confirmed) {
                $fingerprint = $form->get('fingerprint')->getData();
                $done = LongRequest::run($request, fn (): UninstallReport => $this->uninstaller->uninstall($package, \is_string($fingerprint) ? $fingerprint : ''));
                $this->addFlash('success', $this->translator->trans('admin.package_admin.uninstall.done', ['%package%' => $done->name.' '.$done->version]));

                return $this->redirectToRoute('admin_package_index', [], Response::HTTP_SEE_OTHER);
            }
            $report = LongRequest::run($request, fn (): UninstallReport => $this->uninstaller->preview($package));
            $reasons = $report->refusals;
        } catch (PreviewOutdated $e) {
            $report = $e->report;
            $outdated = true;
        } catch (UninstallRefused $e) {
            $reasons = $e->reasons;
        } catch (OperationCancelled) {
            $this->addFlash('warning', $this->translator->trans('admin.package_admin.cancelled'));

            return $this->redirectToRoute('admin_package_index', [], Response::HTTP_SEE_OTHER);
        } finally {
            $this->monitor->end();
        }
        if (null !== $report && (!$form->isSubmitted() || $outdated)) {
            $form = $this->form($report->fingerprint());
        }

        return $this->render('admin/package_uninstall.html.twig', [
            'package' => $package,
            'report' => $report,
            'reasons' => $reasons,
            'outdated' => $outdated,
            'confirm' => $form->createView(),
        ], new Response(status: [] === $reasons && !$outdated && !$form->isSubmitted() ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return FormInterface<mixed>
     */
    private function form(string $fingerprint): FormInterface
    {
        return $this->forms->createNamedBuilder('uninstall', FormType::class, ['fingerprint' => $fingerprint])
            ->add('fingerprint', HiddenType::class)
            ->add('name', TextType::class, ['label' => 'admin.package_admin.uninstall.type_name', 'attr' => ['autocomplete' => 'off', 'autocapitalize' => 'off', 'spellcheck' => 'false']])
            ->getForm();
    }
}
