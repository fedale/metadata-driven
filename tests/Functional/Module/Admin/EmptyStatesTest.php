<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Tests\Support\SignsIn;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The pages of the admin with nothing to list say so all in the same way.
 */
final class EmptyStatesTest extends WebTestCase
{
    use SignsIn;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pages(): iterable
    {
        yield 'objects' => ['/admin/objects/list', 'No objects yet.'];
        yield 'groups' => ['/admin/objects/groups', 'No group yet.'];
        yield 'forms' => ['/admin/forms', 'No forms yet.'];
        yield 'views' => ['/admin/views', 'No views yet.'];
        yield 'dashboards' => ['/admin/dashboards', 'No dashboards yet.'];
        yield 'translations' => ['/admin/translations/it', 'Nothing to translate yet.'];
        yield 'texts' => ['/admin/texts', 'No texts yet.'];
        yield 'navigation' => ['/admin/navigation', 'No section yet'];
        yield 'packages' => ['/admin/packages', 'No package is installed.'];
        yield 'invitations' => ['/admin/members/invitations', 'No invitation waiting.'];
        yield 'portal roles' => ['/admin/roles', 'No portal role yet.'];
        yield 'workflows' => ['/admin/workflows', 'No workflow yet.'];
        yield 'history' => ['/admin/history', 'No records found'];
        yield 'API keys' => ['/admin/api-keys', 'No API key yet.'];
    }

    #[DataProvider('pages')]
    public function testAnEmptyListSaysSo(string $path, string $text): void
    {
        $client = self::createClient();
        self::signInAsSuperAdmin($client);
        $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.md-empty');
        self::assertSelectorTextContains('.md-empty', $text);
        self::assertSelectorExists('.md-empty svg[aria-hidden="true"] :is(path, circle, rect, ellipse)');
    }
}
