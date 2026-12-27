<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\Samples\SampleLoader;
use App\Module\Package\Application\Samples\SampleRemover;
use App\Module\Package\Application\Samples\SamplesOutdated;
use App\Module\Package\Application\Samples\SamplesReport;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Domain\Exception\OperationCancelled;
use App\Module\Package\Domain\Exception\SamplesRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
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
 * The sample records of an installed package: loaded once it is installed, and removed. Whoever
 * installs packages loads them and removes those nobody changed; removing the changed ones too
 * may delete records of others, and is for the super admins, as an uninstall.
 */
#[Route('/admin/packages/samples', name: 'admin_package_samples_')]
final class PackageSamplesController extends AbstractController
{
    public function __construct(
        private readonly SampleLoader $loader,
        private readonly SampleRemover $remover,
        private readonly PackageInstallationRepository $installations,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly OperationMonitor $monitor,
    ) {
    }

    #[Route('/load', name: 'load', methods: ['GET', 'POST'])]
    public function load(Request $request): Response
    {
        $package = $this->package($request);
        $form = $this->forms->createNamedBuilder('load', FormType::class)->getForm()->handleRequest($request);
        $reasons = [];
        if ($form->isSubmitted() && $form->isValid()) {
            LongRequest::releaseSession($request);
            $this->monitor->begin($this->getUser()?->getUserIdentifier() ?? '');
            try {
                $count = LongRequest::run($request, fn (): int => $this->loader->load($package));
                $this->addFlash('success', $this->translator->trans('admin.package_admin.sample_records.loaded', ['%count%' => $count, '%package%' => $package]));

                return $this->redirectToRoute('admin_package_index', [], Response::HTTP_SEE_OTHER);
            } catch (SamplesRefused $e) {
                $reasons = $e->reasons;
            } catch (OperationCancelled) {
                return $this->cancelled();
            } finally {
                $this->monitor->end();
            }
        }
        $installation = $this->installations->findByName($package) ?? throw $this->createNotFoundException('No such package is installed.');

        return $this->render('admin/package_samples_load.html.twig', [
            'package' => $package,
            'count' => Snapshot::samples($installation->getSnapshot()),
            'reasons' => $reasons,
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * What would go, then the button. With ?all=1, the samples changed here too, once the package's
     * name is typed back.
     */
    #[Route('/remove', name: 'remove', methods: ['GET', 'POST'])]
    public function remove(Request $request): Response
    {
        $package = $this->package($request);
        $all = $request->query->getBoolean('all');
        $mayRemoveAll = $this->access->holds(Permissions::SUPER_ADMIN_ROLE);
        if ($all && !$mayRemoveAll) {
            throw $this->createAccessDeniedException('Only a super admin of the workspace removes the samples that were changed.');
        }
        $form = $this->removalForm($all, '')->handleRequest($request);
        if ($form->isSubmitted() && $all && $package !== $form->get('name')->getData()) {
            $form->get('name')->addError(new FormError($this->translator->trans('admin.package_admin.uninstall.wrong_name', ['%name%' => $package])));
        }

        $report = null;
        $reasons = [];
        $outdated = false;
        LongRequest::releaseSession($request);
        $this->monitor->begin($this->getUser()?->getUserIdentifier() ?? '', OperationMonitor::COUNTING);
        try {
            if ($form->isSubmitted() && $form->isValid()) {
                $fingerprint = $form->get('fingerprint')->getData();
                $done = LongRequest::run($request, fn (): SamplesReport => $this->remover->remove($package, $all, \is_string($fingerprint) ? $fingerprint : ''));
                $this->addFlash('success', $this->translator->trans('admin.package_admin.sample_records.removed', ['%count%' => $done->removed(), '%package%' => $package]));

                return $this->redirectToRoute('admin_package_index', [], Response::HTTP_SEE_OTHER);
            }
            $report = LongRequest::run($request, fn (): SamplesReport => $this->remover->preview($package, $all));
        } catch (SamplesOutdated $e) {
            $report = $e->report;
            $outdated = true;
        } catch (SamplesRefused $e) {
            $reasons = $e->reasons;
        } catch (OperationCancelled) {
            return $this->cancelled();
        } finally {
            $this->monitor->end();
        }
        if (null !== $report && (!$form->isSubmitted() || $outdated)) {
            $form = $this->removalForm($all, $report->fingerprint);
        }

        return $this->render('admin/package_samples_remove.html.twig', [
            'package' => $package,
            'all' => $all,
            'may_remove_all' => $mayRemoveAll,
            'report' => $report,
            'reasons' => $reasons,
            'outdated' => $outdated,
            'form' => $form->createView(),
        ], new Response(status: [] === $reasons && !$outdated && !$form->isSubmitted() ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return FormInterface<mixed>
     */
    private function removalForm(bool $all, string $fingerprint): FormInterface
    {
        $form = $this->forms->createNamedBuilder('remove', FormType::class, ['fingerprint' => $fingerprint])->add('fingerprint', HiddenType::class);
        if ($all) {
            $form->add('name', TextType::class, ['label' => 'admin.package_admin.uninstall.type_name', 'attr' => ['autocomplete' => 'off', 'autocapitalize' => 'off', 'spellcheck' => 'false']]);
        }

        return $form->getForm();
    }

    private function cancelled(): Response
    {
        $this->addFlash('warning', $this->translator->trans('admin.package_admin.cancelled'));

        return $this->redirectToRoute('admin_package_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The package the address names, for whoever manages the packages.
     */
    private function package(Request $request): string
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the packages.');
        }
        $package = $request->query->getString('package');
        if (1 !== preg_match('~^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$~D', $package)) {
            throw $this->createNotFoundException('Name a package: vendor/name.');
        }

        return $package;
    }
}
