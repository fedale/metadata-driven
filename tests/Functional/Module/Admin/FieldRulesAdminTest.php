<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Making a field required or unique, or no longer, from the Validation tab of its page.
 */
final class FieldRulesAdminTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('product', 'Product', 'Products');
        $metadata->createField('product', 'code', 'text', 'Code');
        $metadata->createField('product', 'manual', 'file', 'Manual');
        $metadata->createField('product', 'shout', 'formula', 'Shout', settings: ['expression' => '{code}', 'returns' => 'text']);
        self::signInAsSuperAdmin($this->client);
    }

    public function testChangesTheRulesFromTheValidationTab(): void
    {
        $this->client->request('GET', '/admin/objects/product/fields/code?tab=validation');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save the rules', ['rules[required]' => true, 'rules[unique]' => true]);
        self::assertResponseRedirects('/admin/objects/product/fields/code?tab=validation');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Rules saved.');
        self::assertCheckboxChecked('rules[required]');
        self::assertSame([true, true], [$this->field('code')->isRequired, $this->field('code')->isUnique]);

        // Unticked, taken away.
        $form = $this->client->getCrawler()->selectButton('Save the rules')->form();
        unset($form['rules[required]'], $form['rules[unique]']);
        $this->client->submit($form);
        self::assertSame([false, false], [$this->field('code')->isRequired, $this->field('code')->isUnique]);
    }

    public function testARefusalSaysWhyAndKeepsTheRules(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('product', []));

        $this->client->request('GET', '/admin/objects/product/fields/code?tab=validation');
        $this->client->submitForm('Save the rules', ['rules[required]' => true]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'some records have no value in it');
        self::assertCheckboxNotChecked('rules[required]');
        self::assertFalse($this->field('code')->isRequired);
    }

    public function testOffersOnlyTheRulesTheFieldCanHave(): void
    {
        // A file: required, never unique.
        $this->client->request('GET', '/admin/objects/product/fields/manual?tab=validation');
        self::assertSelectorExists('input[name="rules[required]"]');
        self::assertSelectorNotExists('input[name="rules[unique]"]');
        $this->client->submitForm('Save the rules', ['rules[required]' => true]);
        self::assertTrue($this->field('manual')->isRequired);

        // A formula and a system field: neither.
        foreach (['shout', 'active'] as $field) {
            $this->client->request('GET', '/admin/objects/product/fields/'.$field.'?tab=validation');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('input[name="rules[required]"]');
            self::assertSelectorNotExists('input[name="rules[unique]"]');
        }

        // The other tabs print none of the form.
        $this->client->request('GET', '/admin/objects/product/fields/code?tab=general');
        self::assertSelectorNotExists('input[name="rules[required]"]');
    }

    private function field(string $name): FieldDefinitionDto
    {
        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product')->field($name);
    }
}
