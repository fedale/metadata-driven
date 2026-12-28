<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Form;

use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * The form installing a package for real: on the page of its trial, which it confirms, and on the
 * package's details, which install it without one. Read by PackageAdminController::install().
 */
final class PackageInstallForm
{
    public const string NAME = 'install';

    public function __construct(
        private readonly FormFactoryInterface $forms,
    ) {
    }

    /**
     * @return FormInterface<mixed>
     */
    public function create(string $package, ?string $repo): FormInterface
    {
        return $this->forms->createNamedBuilder(self::NAME, FormType::class, ['package' => $package, 'repo' => $repo ?? ''])
            ->add('package', HiddenType::class)
            ->add('repo', HiddenType::class)
            ->add('samples', CheckboxType::class, ['required' => false])
            ->getForm();
    }
}
