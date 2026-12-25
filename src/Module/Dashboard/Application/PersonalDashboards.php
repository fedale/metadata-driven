<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Shared\Message\Message;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * The dashboards of whoever is signed in, made by them and seen by nobody else, administrators
 * included, but by whom they share them with (DashboardSharing, SharedDashboards). Every method here is
 * about the caller's own. They
 * take the permission dashboards.personal, to be opened too: taken away, they wait for its return.
 *
 * They are no part of the model: not in a package, the navigation or the translations.
 */
final readonly class PersonalDashboards
{
    /** The most a member has in a workspace. */
    public const int MAX = 20;

    public function __construct(
        private PersonalDashboardRepository $repository,
        #[Autowire(service: 'app.dashboard.personal.check')]
        private DashboardCheck $check,
        private AccessCheckerInterface $access,
        private Security $security,
    ) {
    }

    public function available(): bool
    {
        return null !== $this->owner();
    }

    /** Whether there is room for one more. */
    public function hasRoom(): bool
    {
        $owner = $this->owner();

        return null !== $owner && \count($this->repository->ownedBy($owner)) < self::MAX;
    }

    /**
     * @return array<string, DashboardDefinition> by id, sorted on their label
     */
    public function all(): array
    {
        $owner = $this->owner();
        $dashboards = [];
        foreach (null === $owner ? [] : $this->repository->ownedBy($owner) as $dashboard) {
            $dashboards[$dashboard->id] = DashboardYaml::saved($dashboard);
        }
        uasort($dashboards, static fn (DashboardDefinition $a, DashboardDefinition $b): int => strcasecmp($a->label, $b->label));

        return $dashboards;
    }

    public function open(string $id): ?DashboardDefinition
    {
        $dashboard = $this->find($id);

        return null === $dashboard ? null : DashboardYaml::saved($dashboard);
    }

    /** Null when there is none, or it is someone else's: which of the two is not told. */
    public function find(string $id): ?Dashboard
    {
        $owner = $this->owner();

        return null === $owner || !Dashboard::isPersonal($id) ? null : $this->repository->find($owner, $id);
    }

    /**
     * @return string its id
     *
     * @throws InvalidDashboard
     */
    public function create(string $source): string
    {
        $owner = $this->ownerOrFail();
        if (!$this->hasRoom()) {
            throw new InvalidDashboard([new Message('dashboard.personal_max', 'You have %max% dashboards of your own, the most there can be: delete one first.', ['max' => self::MAX])]);
        }
        $this->check->verified($source);
        $now = new \DateTimeImmutable();
        $dashboard = Dashboard::personal(Uuid::v7()->toRfc4122(), $source, $now, $now);
        $this->repository->add($owner, $dashboard);

        return $dashboard->id;
    }

    /**
     * @param Dashboard $dashboard one that find() gave
     *
     * @throws InvalidDashboard
     */
    public function update(Dashboard $dashboard, string $source): void
    {
        $this->ownerOrFail();
        $this->check->verified($source);
        $this->repository->save($dashboard->withSource($source));
    }

    public function delete(string $id): void
    {
        $this->repository->delete($this->ownerOrFail(), $id);
    }

    /** The email of whoever is signed in, once they may have dashboards of their own. */
    private function owner(): ?string
    {
        $user = $this->security->getUser();

        return null !== $user && $this->access->holds(Permissions::PERSONAL_DASHBOARDS) ? $user->getUserIdentifier() : null;
    }

    private function ownerOrFail(): string
    {
        return $this->owner() ?? throw new \LogicException('No one signed in who may have dashboards of their own.');
    }
}
