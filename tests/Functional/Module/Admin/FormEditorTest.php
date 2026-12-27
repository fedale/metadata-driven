<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesRegistrationForm;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The visual editor of a form: what the page gives it to choose from. What it writes is tested with its
 * model (tests/JavaScript/form_model.test.mjs).
 */
final class FormEditorTest extends WebTestCase
{
    use CreatesRegistrationForm;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createRegistrationForm(self::getContainer());
    }

    public function testANewFormAndASavedOneHaveTheVisualTab(): void
    {
        foreach (['/admin/forms/new', '/admin/forms/registration'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $editor = $crawler->filter('[data-controller~="form-structure-editor"]');
            self::assertCount(1, $editor, $url);
            self::assertSame('form-structure-editor:write->form-editor#write', $editor->attr('data-action'));
            self::assertSelectorExists('button[data-action="form-editor#showVisual form-structure-editor#open"]');
            // Every text of the editor has its translation.
            self::assertStringNotContainsString('admin.', (string) $editor->attr('data-form-structure-editor-texts-value'));
            // Without JavaScript, the text as it is.
            self::assertStringContainsString('label: User registration', $crawler->filter('textarea')->text(null, false));
        }
    }

    public function testTheCatalogueTellsWhereTheRelationsPoint(): void
    {
        $catalogue = $this->catalogue();
        $registry = self::getContainer()->get(MetadataRegistryInterface::class);

        self::assertSame(['account', 'phone', 'profile', 'qualification'], array_keys($catalogue['objects']));
        self::assertSame(['label' => 'Profile', 'plural' => 'Profiles'], array_diff_key($catalogue['objects']['profile'], ['fields' => 1]));
        self::assertSame(array_keys($registry->getObject('profile')->fields), array_keys($catalogue['objects']['profile']['fields']));
        $account = $catalogue['objects']['profile']['fields']['account'];
        self::assertSame(['Account', 'account', true, false], [$account['label'], $account['target'], $account['unique'], $account['system']]);
        self::assertNull($catalogue['objects']['profile']['fields']['city']['target']);
        self::assertTrue($catalogue['objects']['account']['fields']['email']['required']);
        self::assertSame(4, $catalogue['maxLevels']);
    }

    public function testAServiceFieldIsOfATypeTheMetadataAccepts(): void
    {
        $types = array_keys($this->catalogue()['serviceTypes']);
        self::assertContains('boolean', $types);
        self::assertSame([], array_intersect(['relation', 'many_to_many', 'file', 'formula', 'rollup'], $types));
    }

    /**
     * @return array{objects: array<string, array{label: string, plural: string, fields: array<string, array{label: string, type: string, required: bool, system: bool, unique: bool, target: string|null}>}>, serviceTypes: array<string, string>, maxLevels: int}
     */
    private function catalogue(): array
    {
        $crawler = $this->client->request('GET', '/admin/forms/registration');
        /** @var array{objects: array<string, array{label: string, plural: string, fields: array<string, array{label: string, type: string, required: bool, system: bool, unique: bool, target: string|null}>}>, serviceTypes: array<string, string>, maxLevels: int} $catalogue */
        $catalogue = json_decode((string) $crawler->filter('[data-controller~="form-structure-editor"]')->attr('data-form-structure-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);

        return $catalogue;
    }
}
