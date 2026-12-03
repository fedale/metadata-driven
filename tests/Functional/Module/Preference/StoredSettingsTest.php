<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Preference;

use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceSwitcher;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\SettingBundle\Contract\SettingsManagerInterface;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every setting stored by fedale/setting-bundle, on the console: the free-form ones and the scoped
 * ones, created, changed, deactivated and deleted by a system admin.
 */
final class StoredSettingsTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    protected function tearDown(): void
    {
        // The test's own session, left in the console's: back to the tests' workspace.
        self::getContainer()->get(WorkspaceSwitcher::class)->leave();
        parent::tearDown();
    }

    public function testTheSystemAdminManagesTheFreeFormSettings(): void
    {
        $this->signInOnTheConsole();
        $this->client->request('GET', '/console/settings');
        $this->client->clickLink('Every stored setting');
        self::assertSelectorTextContains('h1', 'Every stored setting');
        self::assertSelectorTextContains('main, body', 'No setting stored here.');

        $this->client->clickLink('New setting');
        $this->client->submitForm('Save', ['setting[tenant]' => '0', 'setting[key]' => 'general.limits', 'setting[type]' => 'json', 'setting[value]' => '{"users": 10, "tags": ["a"]}', 'setting[active]' => true]);
        self::assertResponseRedirects('/console/settings/stored?tab=free', 303);
        self::assertSame(['users' => 10, 'tags' => ['a']], $this->settings()->get('general.limits', null, 0));
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody tr', 'general.limits');
        self::assertSelectorTextContains('tbody tr', 'System');
        self::assertSelectorTextContains('tbody tr', '{"users":10,"tags":["a"]}');

        // A value that is not of its type is refused, on its field.
        $this->client->clickLink('Change');
        self::assertSelectorExists('#setting_key[disabled]');
        $this->client->submitForm('Save', ['setting[type]' => 'int', 'setting[value]' => 'ten']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="setting"]', 'This value is no int.');
        $this->client->submitForm('Save', ['setting[type]' => 'int', 'setting[value]' => '10']);
        self::assertSame(10, $this->settings()->get('general.limits', null, 0));
        $line = self::systemAdminLine('setting.saved');
        self::assertSame(['tenant' => 0, 'key' => 'general.limits'], $line->context['subject']);
        self::assertSame(['old' => '{"users":10,"tags":["a"]}', 'new' => '10', 'active' => true], $line->context['details']);

        // Deactivated: kept, not read.
        $crawler = $this->client->request('GET', '/console/settings/stored');
        $this->client->submit($crawler->selectButton('Deactivate')->form());
        self::assertSame('none', $this->settings()->get('general.limits', 'none', 0));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('tbody tr', 'No');
        $this->client->submit($crawler->selectButton('Activate')->form());
        self::assertSame(10, $this->settings()->get('general.limits', null, 0));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Delete')->form());
        self::assertSame(['old' => '10'], self::systemAdminLine('setting.deleted')->context['details']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Setting deleted.');
        self::assertSame('none', $this->settings()->get('general.limits', 'none', 0));
    }

    public function testTheSystemAdminManagesTheScopedSettings(): void
    {
        self::getContainer()->get(PreferenceSettings::class)->save(PreferenceLevel::Workspace, ['theme' => 'dark']);
        self::getContainer()->get(WorkspaceBranding::class)->changeColor('#6644ff');
        $number = $this->workspaceNumber();
        // A value whose setting is no longer declared: an orphan.
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO core.setting_scoped (tenant_id, namespace, level, scope_id, setting_key, value, created_at, updated_at) VALUES (?, 'app.preferences', 'global', '', 'gone', 'x', now(), now())",
            [$number],
        );
        $this->signInOnTheConsole();

        $crawler = $this->client->request('GET', '/console/settings/stored', ['tab' => 'scoped', 'tenant' => (string) $number]);
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): string => preg_replace('/\s+/', ' ', trim($row->text())) ?? '');
        self::assertCount(3, $rows);
        self::assertStringContainsString('app.branding', $rows[0]);
        self::assertStringContainsString("On the workspace's settings page", $rows[0]);
        self::assertStringContainsString('gone not declared', $rows[1]);
        self::assertStringContainsString('theme dark', $rows[2]);

        // Changed, and checked against the setting: one of its choices.
        $this->client->click($crawler->filter('tbody tr')->eq(2)->selectLink('Change')->link());
        $this->client->submitForm('Save', ['setting[value]' => 'sepia']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="setting"]', 'Refused:');
        $this->client->submitForm('Save', ['setting[value]' => 'light']);
        self::assertResponseRedirects('/console/settings/stored?tab=scoped', 303);

        // The orphan is deleted; the branding's value can't be, here.
        $crawler = $this->client->request('GET', '/console/settings/stored', ['tab' => 'scoped', 'tenant' => (string) $number]);
        self::assertCount(0, $crawler->filter('tbody tr')->eq(0)->filter('form'));
        $this->client->submit($crawler->filter('tbody tr')->eq(1)->selectButton('Delete')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextNotContains('tbody', 'gone');

        // A new one: a declared setting, a scope, a value.
        $this->client->request('GET', '/console/settings/stored/scoped');
        $this->client->submitForm('Save', ['setting[tenant]' => '0', 'setting[setting]' => 'app.preferences locale', 'setting[scope]' => 'grid:', 'setting[value]' => 'it']);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Save', ['setting[tenant]' => '0', 'setting[setting]' => 'app.preferences locale', 'setting[scope]' => 'global', 'setting[value]' => 'it']);
        self::assertResponseRedirects();
        self::assertSame('it', self::getContainer()->get(PreferencesInterface::class)->storedAt(Preference::Locale, PreferenceLevel::System));
        self::assertSame('light', self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT value FROM core.setting_scoped WHERE tenant_id = ? AND namespace = 'app.preferences' AND setting_key = 'theme'",
            [$number],
        ));
    }

    public function testAMemberOfAWorkspaceHasNoWayIn(): void
    {
        self::signIn($this->client, 'bea@example.com', ['ROLE_SUPER_ADMIN']);
        // The console is on a host of its own: a workspace's has none of it.
        $this->client->request('GET', '/console/settings/stored');
        self::assertResponseStatusCodeSame(404);
    }

    private function signInOnTheConsole(): void
    {
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
    }

    /** The tests' workspace: its number is its tenant in the settings' tables. */
    private function workspaceNumber(): int
    {
        return self::getContainer()->get(TenantProviderInterface::class)->getCurrentTenantId();
    }

    private function settings(): SettingsManagerInterface
    {
        return self::getContainer()->get(SettingsManagerInterface::class);
    }
}
