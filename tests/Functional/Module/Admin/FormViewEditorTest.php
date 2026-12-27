<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The visual editor of a form view: what the page gives it to place, and what a new view starts with.
 */
final class FormViewEditorTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createPetObject(self::getContainer());
        self::getContainer()->get(MetadataManagerInterface::class)->createField('pet', 'secret', 'password', 'Secret');
    }

    public function testANewViewStartsWithEveryFieldInOneGroup(): void
    {
        $crawler = $this->client->request('GET', '/admin/objects/pet/views/new/form');
        self::assertResponseIsSuccessful();
        $source = $crawler->filter('textarea[name="view[source]"]')->text(null, false);
        self::assertStringStartsWith("<fieldset>\n    <legend>Pet</legend>\n    {name}\n", $source);
        self::assertStringContainsString('{secret}', $source);
        self::assertStringNotContainsString('{active}', $source);

        // Saved as it is, and stored as the editor reads it.
        $this->client->submitForm('Save', ['view[name]' => 'main', 'view[source]' => $source]);
        self::assertResponseRedirects('/admin/objects/pet/views', 303);
        self::assertSame($source, self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Form)?->source);
        $this->client->request('GET', '/o/pet/new');
        self::assertSelectorTextContains('.md-view-layout fieldset legend', 'Pet');
    }

    public function testThePageTellsTheEditorWhatThereIsToPlace(): void
    {
        $crawler = $this->client->request('GET', '/admin/objects/pet/views/new/form');
        $editor = $crawler->filter('[data-controller~="form-view-editor"]');
        self::assertSame('html', $editor->attr('data-form-editor-language-value'));
        self::assertSelectorExists('button[data-action="form-editor#showVisual form-view-editor#open"]');
        self::assertSelectorTextContains('[data-form-editor-target="yamlTab"]', 'HTML layout');
        // Nothing saved to preview yet.
        self::assertSelectorNotExists('iframe');

        /** @var array{fields: array<string, array{label: string, type: string, required: bool}>} $catalogue */
        $catalogue = json_decode((string) $editor->attr('data-form-view-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(array_keys(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->fields), array_keys($catalogue['fields']));
        self::assertSame('Name', $catalogue['fields']['name']['label']);
        self::assertTrue($catalogue['fields']['name']['required']);
        self::assertStringNotContainsString('admin.view.', (string) $editor->attr('data-form-view-editor-texts-value'));

        self::getContainer()->get(MetadataManagerInterface::class)->saveView('pet', ViewKind::Form, 'main', '<h2>By hand</h2>{name}');
        $crawler = $this->client->request('GET', '/admin/objects/pet/views/form/main');
        self::assertSame('/o/pet/new?view=main', $crawler->filter('iframe')->attr('data-src'));
        self::assertSame('<h2>By hand</h2>{name}', $crawler->filter('textarea[name="view[source]"]')->text(null, false));
    }
}
