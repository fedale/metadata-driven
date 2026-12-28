<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Package\Application\ProblemMessages;
use App\Module\Package\Application\Source\PackageOffer;
use App\Module\Package\Application\Source\PackageSources;
use App\Module\Package\Application\Source\PackageSummaries;
use App\Module\Package\Domain\Exception\PackageSourceFailed;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\UI\Form\PackageInstallForm;
use App\Module\Package\UI\InstallTime;
use App\Module\Package\UI\LongRequest;
use App\Module\Package\UI\PackageReadme;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What a package an index offers is for and what it holds, before trying its install: its page,
 * and its few lines in the list of those available. Read from its archive, never installed.
 */
#[Route('/admin/packages/available', name: 'admin_package_')]
final class PackageDetailsController extends AbstractController
{
    private const string NAME = '[a-z][a-z0-9-]*';

    public function __construct(
        private readonly PackageSources $sources,
        private readonly PackageSummaries $summaries,
        private readonly PackageInstallationRepository $installations,
        private readonly AccessCheckerInterface $access,
        private readonly PackageReadme $readme,
        private readonly PackageInstallForm $installForm,
    ) {
    }

    #[Route('/{repo}/{vendor}/{name}', name: 'details', requirements: ['repo' => self::NAME, 'vendor' => self::NAME, 'name' => self::NAME], methods: ['GET'])]
    public function details(string $repo, string $vendor, string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        LongRequest::releaseSession($request);
        $offer = $summary = null;
        $reasons = [];
        try {
            $located = $this->sources->locate($vendor.'/'.$name, source: $repo);
            $offer = PackageOffer::of($located, $this->installations->findByName($located->entry->name));
            $summary = $this->summaries->of($located);
        } catch (PackageSourceFailed|InvalidPackage $e) {
            $reasons = self::reasons($e);
        }

        // What an install brings along: when it cannot be told, the page says why and stays.
        $missing = [];
        $unknown = [];
        if (null !== $summary && PackageOffer::INSTALL === $offer->action) {
            try {
                $missing = $this->summaries->missingRequirements($offer->located, $summary);
            } catch (PackageSourceFailed|InvalidPackage $e) {
                $unknown = self::reasons($e);
            }
        }
        // For browsing only, from beside the index: none when it does not classify its packages.
        $categories = null === $summary ? null : $this->sources->categories($offer->located->index);
        $category = $categories?->categoryOf($vendor.'/'.$name);
        // Not offered when a package it requires cannot be had: the trial says what is wrong.
        $installable = null !== $summary && PackageOffer::INSTALL === $offer->action && [] === $unknown;
        $records = ($summary->records ?? 0) + array_sum(array_column($missing, 'records'));

        return $this->render('admin/package_details.html.twig', [
            'package' => $vendor.'/'.$name,
            'offer' => $offer,
            'summary' => $summary,
            'reasons' => $reasons,
            'category' => null === $category ? null : ['name' => $category, 'label' => $categories->labels[$category]],
            'tags' => $categories?->tagsOf($vendor.'/'.$name) ?? [],
            'missing' => $missing,
            'unknown' => $unknown,
            'installed' => $this->installedVersions(array_keys($summary->requires ?? [])),
            'time' => $installable ? InstallTime::of($records) : null,
            'install' => $installable ? $this->installForm->create($summary->name.'@'.$summary->version, $offer->located->source)->createView() : null,
            'readme' => null === $summary?->readme ? null : $this->readme->toHtml($summary->readme),
        ], new Response(status: [] === $reasons ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * The few lines of the list, for the frame that asks for them once it is on screen.
     */
    #[Route('/{repo}/{vendor}/{name}/summary', name: 'summary', requirements: ['repo' => self::NAME, 'vendor' => self::NAME, 'name' => self::NAME], methods: ['GET'])]
    public function summary(string $repo, string $vendor, string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        // Several rows ask at once: they must not wait for each other.
        LongRequest::releaseSession($request);
        $summary = null;
        try {
            $summary = $this->summaries->of($this->sources->locate($vendor.'/'.$name, source: $repo));
        } catch (PackageSourceFailed|InvalidPackage) {
            // The row says it cannot be read; its page says why.
        }

        return $this->render('admin/_package_summary.html.twig', [
            'package' => $vendor.'/'.$name,
            'repo' => $repo,
            'summary' => $summary,
            'loading' => false,
        ]);
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, string> name => version, those installed
     */
    private function installedVersions(array $names): array
    {
        $versions = [];
        foreach ($names as $name) {
            if (null !== ($installation = $this->installations->findByName($name))) {
                $versions[$name] = $installation->getVersion();
            }
        }

        return $versions;
    }

    /**
     * @return list<string|Message|MessageList>
     */
    private static function reasons(PackageSourceFailed|InvalidPackage $e): array
    {
        return $e instanceof InvalidPackage ? ProblemMessages::all($e->problems) : [$e->text()];
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the packages.');
        }
    }
}
