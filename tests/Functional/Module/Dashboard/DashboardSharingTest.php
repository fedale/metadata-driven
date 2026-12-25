<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\DashboardSharing;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Notification\Application\NotificationStore;
use App\Module\Notification\Application\NotificationView;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A member's own dashboard shared with members and roles: opened by them, with their own rights.
 *
 * ada makes it; bob reads the deals, carl nothing.
 */
final class DashboardSharingTest extends WebTestCase
{
    use SignsIn;

    private const string ADA = 'ada@example.com';
    private const string BOB = 'bob@example.com';
    private const string CARL = 'carl@example.com';
    private const string ADMIN = 'admin@example.com';

    private KernelBrowser $client;
    private WorkspaceRolesInterface $roles;
    private DashboardShareRepository $shares;
    private string $id;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $container->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => 'Chairs']));
        $container->get(PermissionSynchronizer::class)->syncAll();
        $this->roles = $container->get(WorkspaceRolesInterface::class);
        $read = Permissions::record('deal', RecordAction::Read);
        $this->roles->createRole('ROLE_MAKER', null, [$read, Permissions::PERSONAL_DASHBOARDS]);
        $this->roles->createRole('ROLE_SALES', null, [$read]);
        $this->roles->createRole('ROLE_BOSS', null, []);
        $this->roles->setChildRoles('ROLE_BOSS', ['ROLE_SALES']);
        foreach ([self::ADA => ['ROLE_MAKER', 'ROLE_SALES'], self::BOB => ['ROLE_BOSS'], self::CARL => [], self::ADMIN => [Permissions::SUPER_ADMIN_ROLE]] as $email => $roles) {
            self::createUser($email);
            foreach ($roles as $role) {
                $container->get(RbacManagerInterface::class)->assign($email, $role);
            }
        }
        $this->id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable();
        $container->get(PersonalDashboardRepository::class)->add(self::ADA, Dashboard::personal($this->id, "label: Our deals\ntiles: [{ type: number, label: Deals, object: deal }]", $now, $now));
        $this->shares = $container->get(DashboardShareRepository::class);
    }

    public function testTheOwnerSharesAndStops(): void
    {
        $this->as(self::ADA);
        $this->client->request('GET', '/d/'.$this->id);
        $this->client->clickLink('Share');
        self::assertSelectorTextContains('main', 'You share it with nobody.');

        $this->client->submitForm('Share', ['share_member[with]' => ' Carl@Example.com ']);
        self::assertResponseRedirects($this->sharing(), 303);
        $crawler = $this->client->followRedirect();
        // One's own roles only.
        self::assertSame(['Choose…', 'ROLE_MAKER', 'ROLE_SALES'], $crawler->filter('[name="share_role[with]"] option')->each(static fn ($option): string => $option->text()));
        $this->client->submit($crawler->filter('form[name="share_role"]')->form(['share_role[with]' => 'ROLE_SALES']));
        self::assertResponseRedirects($this->sharing(), 303);
        $crawler = $this->client->followRedirect();
        self::assertSame([self::CARL, 'ROLE_SALES'], $crawler->filter('tbody td:first-child')->each(static fn ($cell): string => $cell->text()));

        foreach (['nobody@example.com' => 'No member of the workspace has the email "nobody@example.com".', self::ADA => 'It is yours already.', '' => 'should not be blank', 'carl' => 'has the email "carl"'] as $email => $error) {
            $crawler = $this->client->request('GET', $this->sharing());
            $crawler = $this->client->submit($crawler->filter('form[name="share_member"]')->form(['share_member[with]' => $email]));
            self::assertStringContainsString($error, $crawler->filter('main')->text());
        }
        self::assertCount(2, $this->shares->of($this->id));

        $crawler = $this->client->request('GET', $this->sharing());
        $this->client->submit($crawler->filter('[aria-label="Stop sharing with '.self::CARL.'"]')->form());
        self::assertResponseRedirects($this->sharing(), 303);
        self::assertSame(['ROLE_SALES'], array_column($this->shares->of($this->id), 'role'));
    }

    public function testWhomItIsSharedWithOpenItWithTheirOwnRights(): void
    {
        $this->assertSeen(self::BOB, false);
        $this->shares->shareWithRole($this->id, 'ROLE_SALES');
        $this->shares->shareWithMember($this->id, self::CARL);

        // Through a role containing it.
        $this->assertSeen(self::BOB, true);
        $this->client->request('GET', '/dashboards');
        self::assertSelectorTextSame('#dashboards-shared', 'Shared with me');
        self::assertSelectorTextContains('.md-tile', 'By Ada Lovelace');
        self::assertSelectorNotExists('#dashboards-mine');
        $this->client->request('GET', '/d/'.$this->id);
        self::assertSelectorTextContains('main', 'Shared by Ada Lovelace');
        self::assertSelectorNotExists('.md-page__actions');
        $this->client->request('GET', '/d/'.$this->id.'/tiles/1');
        self::assertSelectorTextContains('turbo-frame', '1');
        // Not to change, nor to share further.
        foreach (['/dashboards/mine/'.$this->id, $this->sharing()] as $url) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, $url);
                self::assertResponseStatusCodeSame(404);
            }
        }

        // carl may not read the deals: told so, not why.
        $this->assertSeen(self::CARL, true);
        $this->client->request('GET', '/d/'.$this->id.'/tiles/1');
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
        self::assertSelectorTextNotContains('turbo-frame', '"deal"');

        // A super admin was given none of it.
        $this->assertSeen(self::ADMIN, false);
        $this->shares->shareWithMember($this->id, self::ADMIN);
        $this->assertSeen(self::ADMIN, true);
        $this->client->request('GET', '/d/'.$this->id);
        // To copy, at most.
        self::assertSelectorNotExists('.md-page__actions a[href^="/dashboards/mine/'.$this->id.'"]');
    }

    public function testWhomItReachesFirstIsNotified(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->changeLocale(self::BOB, 'it');
        $this->as(self::ADA);
        $this->shareWith('member', self::CARL);
        self::assertSame(['Ada Lovelace shared the dashboard "Our deals" with you'], $this->titles(self::CARL));
        self::assertSame([], $this->titles(self::BOB));

        // Twice: once is enough.
        $this->shareWith('member', self::CARL);
        self::assertCount(1, $this->titles(self::CARL));

        // Through a role containing it, in the language of each; not who shares, who holds it too, nor who sees it already.
        self::getContainer()->get(RbacManagerInterface::class)->assign(self::CARL, 'ROLE_SALES');
        $this->shareWith('role', 'ROLE_SALES');
        self::assertSame(['Ada Lovelace ha condiviso con te la dashboard "Our deals"'], $this->titles(self::BOB));
        self::assertCount(1, $this->titles(self::CARL));
        self::assertSame([], $this->titles(self::ADA));
        self::assertSame([], $this->titles(self::ADMIN));
        $this->shareWith('member', self::BOB);
        self::assertCount(1, $this->titles(self::BOB));

        $this->as(self::BOB);
        $this->client->request('GET', '/notifications/'.$this->notifications(self::BOB)[0]->id.'/open');
        self::assertResponseRedirects('/d/'.$this->id, 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testItEnds(): void
    {
        $this->shares->shareWithRole($this->id, 'ROLE_SALES');
        $this->shares->shareWithMember($this->id, self::CARL);

        // The permission of its owner taken away, then back.
        $this->roles->setPermissions('ROLE_MAKER', []);
        $this->assertSeen(self::CARL, false);
        $this->roles->setPermissions('ROLE_MAKER', [Permissions::PERSONAL_DASHBOARDS]);
        $this->assertSeen(self::CARL, true);

        $this->roles->renameRole('ROLE_SALES', 'ROLE_SELLERS');
        $this->assertSeen(self::BOB, true);
        $this->roles->deleteRole('ROLE_SELLERS');
        self::assertSame([self::CARL], array_column($this->shares->of($this->id), 'email'));
        $this->assertSeen(self::BOB, false);

        $users = self::getContainer()->get(UserManagerInterface::class);
        $workspace = self::getContainer()->get(CurrentWorkspace::class)->id();
        $users->removeFromWorkspace(self::CARL, $workspace);
        self::assertSame([], $this->shares->of($this->id));
        $this->shares->shareWithMember($this->id, self::CARL);
        self::assertSame([], $this->shares->of($this->id), 'No member any more.');

        $this->shares->shareWithMember($this->id, self::BOB);
        $users->removeFromWorkspace(self::ADA, $workspace);
        $this->assertSeen(self::BOB, false);
    }

    public function testARoleOfOthersIsRefusedAndThereIsAMost(): void
    {
        $this->as(self::ADA);
        $crawler = $this->client->request('GET', $this->sharing());
        $form = $crawler->filter('form[name="share_role"]')->form();
        $form->disableValidation();
        $this->client->submit($form, ['share_role[with]' => 'ROLE_BOSS']);
        self::assertSame([], $this->shares->of($this->id));

        for ($i = 0; $i < DashboardSharing::MAX; ++$i) {
            $this->shares->shareWithRole($this->id, 'ROLE_'.$i);
        }
        $crawler = $this->client->request('GET', $this->sharing());
        $crawler = $this->client->submit($crawler->filter('form[name="share_member"]')->form(['share_member[with]' => self::BOB]));
        self::assertStringContainsString('It is shared with 50 members and roles', $crawler->filter('main')->text());

        // Who manages the roles chooses among them all.
        self::getContainer()->get(RbacManagerInterface::class)->assign(self::ADA, Permissions::ROLES);
        $crawler = $this->client->request('GET', $this->sharing());
        self::assertStringContainsString('ROLE_BOSS', $crawler->filter('[name="share_role[with]"]')->text());
    }

    private function shareWith(string $kind, string $with): void
    {
        $crawler = $this->client->request('GET', $this->sharing());
        $this->client->submit($crawler->filter('form[name="share_'.$kind.'"]')->form(['share_'.$kind.'[with]' => $with]));
        self::assertResponseRedirects($this->sharing(), 303);
    }

    /**
     * @return list<NotificationView>
     */
    private function notifications(string $email): array
    {
        return self::getContainer()->get(NotificationStore::class)->latest($email, 10);
    }

    /**
     * @return list<string>
     */
    private function titles(string $email): array
    {
        return array_column($this->notifications($email), 'title');
    }

    private function sharing(): string
    {
        return '/dashboards/mine/'.$this->id.'/sharing';
    }

    private function as(string $email): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email));
    }

    private function assertSeen(string $email, bool $seen): void
    {
        $this->as($email);
        $this->client->request('GET', '/d/'.$this->id);
        self::assertResponseStatusCodeSame($seen ? 200 : 404, $email);
        $this->client->request('GET', '/d/'.$this->id.'/tiles/1');
        self::assertResponseStatusCodeSame($seen ? 200 : 404, $email);
        $crawler = $this->client->request('GET', '/dashboards');
        self::assertSame($seen, str_contains($crawler->filter('main')->text(), 'Our deals'), $email);
    }
}
