<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The no-code builder, driven through HTTP as a browser would.
 */
final class AdminControllerTest extends WebTestCase
{
    use SignsIn;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
    }

    public function testBuildsAnObjectWithFieldsFromTheUi(): void
    {
        $this->createObject('book', 'Book', 'Books');
        self::assertResponseRedirects('/admin/objects/book/fields', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Object "book" created, with its table.');

        $this->addField('book', 'text', ['name' => 'title', 'label' => 'Title', 'required' => true, 'settings' => ['maxLength' => '200']]);
        $this->addField('book', 'select', ['name' => 'genre', 'label' => 'Genre', 'settings' => ['options' => "novel | Novel\nessay | Essay\npoetry"]]);
        $this->addField('book', 'number', ['name' => 'price', 'label' => 'Price', 'settings' => ['decimals' => '2']]);

        $book = $this->registry()->getObject('book');
        self::assertSame(['title', 'genre', 'price', 'active', 'listed', 'visible'], array_keys($book->fields));
        self::assertTrue($book->field('title')->isRequired);
        self::assertSame(200, $book->field('title')->settings['maxLength']);
        // assertEquals: JSONB does not keep the key order.
        self::assertEquals([
            ['value' => 'novel', 'label' => 'Novel'],
            ['value' => 'essay', 'label' => 'Essay'],
            ['value' => 'poetry', 'label' => 'poetry'],
        ], $book->field('genre')->settings['options']);

        // The columns exist, and the records grid works at once.
        $columns = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = 'data' AND table_name = 'c_book' ORDER BY ordinal_position",
        );
        self::assertSame(['id', 'created_at', 'updated_at', 'created_by', 'deleted_at', 'sort', 'active', 'listed', 'visible', 'title', 'genre', 'price'], $columns);
        $this->client->request('GET', '/o/book');
        self::assertResponseIsSuccessful();
    }

    public function testShowsTheErrorsNextToTheInputs(): void
    {
        $this->createObject('Bad Name', 'Book', '');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.gv-form-row:has(#object_name) .gv-form-error', 'lowercase letters');
        self::assertAnySelectorTextContains('.gv-form-error', 'This value should not be blank.');

        $this->createObject('book', 'Book', 'Books');
        $this->createObject('book', 'Book', 'Books');
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'An object named "book" already exists.');

        // Settings errors come from the field type itself.
        $this->addField('book', 'select', ['name' => 'genre', 'label' => 'Genre', 'settings' => ['options' => "novel\nnovel"]]);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'value "novel" is duplicated');
        self::assertFalse($this->registry()->getObject('book')->hasField('genre'));
    }

    public function testAddsAFileFieldFromTheUi(): void
    {
        $this->createObject('product', 'Product', 'Products');
        $this->addField('product', 'file', ['name' => 'manual', 'label' => 'Manual', 'settings' => ['accept' => 'application/pdf', 'maxSize' => '5']]);
        self::assertResponseRedirects();

        $manual = $this->registry()->getObject('product')->field('manual');
        self::assertSame('file', $manual->type);
        // assertEquals: JSONB does not keep the key order.
        self::assertEquals(['accept' => 'application/pdf', 'maxSize' => 5, 'image' => false, 'multiple' => false, 'max' => null], $manual->settings);
        $type = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT data_type FROM information_schema.columns WHERE table_schema = 'data' AND table_name = 'c_product' AND column_name = 'manual'",
        );
        self::assertSame('uuid', $type);

        $this->addField('product', 'file', ['name' => 'leaflet', 'label' => 'Leaflet', 'unique' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'which cannot be unique');
    }

    public function testAddsATagsFieldWithItsSuggestions(): void
    {
        $this->createObject('ticket', 'Ticket', 'Tickets');
        $this->addField('ticket', 'tags', ['name' => 'labels', 'label' => 'Labels', 'settings' => ['options' => "Urgent\n\n  Later  \n", 'max' => '5']]);
        self::assertResponseRedirects();

        // assertEquals: JSONB does not keep the key order.
        self::assertEquals(['options' => ['Urgent', 'Later'], 'restrict' => false, 'max' => 5, 'maxLength' => 50], $this->registry()->getObject('ticket')->field('labels')->settings);
        $crawler = $this->client->request('GET', '/admin/objects/ticket/fields/labels?tab=settings');
        self::assertSame("Urgent\nLater", $crawler->filter('textarea[name="field_settings[settings][options]"]')->text(null, false));

        $this->addField('ticket', 'tags', ['name' => 'keywords', 'label' => 'Keywords', 'settings' => ['options' => "urgent\nUrgent"]]);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'is already there');
    }

    public function testRelationFieldsOfferTheObjectsAsTargets(): void
    {
        $this->createObject('author', 'Author', 'Authors');
        $this->addField('author', 'text', ['name' => 'full_name', 'label' => 'Full name']);
        $this->createObject('book', 'Book', 'Books');

        $crawler = $this->client->request('GET', '/admin/objects/book/fields/new/relation');
        self::assertSame(['', 'author', 'book'], $crawler->filter('select[name="field[settings][target]"] option')->extract(['value']));

        $this->addField('book', 'relation', ['name' => 'author', 'label' => 'Author', 'settings' => [
            'target' => 'author', 'onDelete' => 'restrict', 'inverseName' => 'books', 'inverseLabel' => 'Books',
        ]]);

        $relation = $this->registry()->getObject('book')->field('author')->relation();
        self::assertNotNull($relation);
        self::assertSame('author', $relation->target);
        self::assertSame('books', $relation->inverseName);

        $this->client->request('GET', '/admin/objects/author/fields');
        self::assertSelectorTextContains('main', 'Pointed at by');
        self::assertSelectorTextContains('main', 'book.author');
    }

    public function testTheListOfFieldsTellsTheSettingsInWords(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('author', 'Author', 'Authors');
        $metadata->createObject('book', 'Book', 'Books');
        $metadata->createField('book', 'author', 'relation', 'Author', settings: ['target' => 'author', 'onDelete' => 'cascade']);
        $metadata->createField('book', 'notes', 'text', 'Notes', settings: ['maxLength' => 500, 'multiline' => true]);
        $metadata->createField('book', 'shelf', 'select', 'Shelf', settings: ['options' => array_map(static fn (string $shelf): array => ['value' => $shelf, 'label' => 'Shelf '.strtoupper($shelf)], range('a', 'g'))]);

        $crawler = $this->client->request('GET', '/admin/objects/book/fields');
        self::assertResponseIsSuccessful();
        $settings = $crawler->filter('ul.md-settings')->each(static fn ($list): array => $list->filter('li')->each(static fn ($item): string => $item->text()));

        self::assertSame(['Related object: Authors', 'When the related record is deleted: Delete this record too'], $settings[0]);
        self::assertSame(['Maximum length: 500', 'Multiline'], $settings[1]);
        self::assertSame('Options: Shelf A, Shelf B, Shelf C, Shelf D, Shelf E +2', $settings[2][0]);
    }

    public function testCreatesAManyToManyField(): void
    {
        $this->createObject('contact', 'Contact', 'Contacts');
        $this->createObject('tag', 'Tag', 'Tags');

        $crawler = $this->client->request('GET', '/admin/objects/contact/fields/new/many_to_many');
        self::assertSame(['unlink', 'restrict'], $crawler->filter('select[name="field[settings][onDelete]"] option')->extract(['value']));

        $this->addField('contact', 'many_to_many', ['name' => 'tags', 'label' => 'Tags', 'settings' => [
            'target' => 'tag', 'onDelete' => 'restrict', 'inverseName' => 'contacts', 'max' => '5',
        ]]);

        $settings = $this->registry()->getObject('contact')->field('tags')->manyToMany();
        self::assertNotNull($settings);
        self::assertSame('tag', $settings->target);
        self::assertSame(5, $settings->max);

        $this->client->request('GET', '/admin/objects/tag/fields');
        self::assertSelectorTextContains('main', 'contact.tags, many-to-many');
        self::assertSelectorTextContains('main', 'on delete: restrict');
    }

    public function testConfiguresLabelsSearchAndRecordLabel(): void
    {
        $this->createObject('author', 'Author', 'Authors');
        $this->addField('author', 'text', ['name' => 'full_name', 'label' => 'Full name']);
        $this->addField('author', 'text', ['name' => 'city', 'label' => 'City']);

        $this->client->request('GET', '/admin/objects/author/label-search');
        $this->client->submitForm('Save labels', ['labels[labelSingular]' => 'Writer', 'labels[labelPlural]' => 'Writers']);
        $this->client->followRedirect();
        $this->client->submitForm('Save record label', ['label_field[field]' => 'city']);
        $this->client->followRedirect();
        $this->client->submitForm('Save search', ['search[handler]' => 'phrase', 'search[fields]' => ['full_name']]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Search saved');

        $author = $this->registry()->getObject('author');
        self::assertSame('Writers', $author->labelPlural);
        self::assertSame('city', $author->labelField);
        self::assertSame('phrase', $author->searchHandler);
        self::assertSame(['full_name'], $author->searchFields);

        $this->client->request('GET', '/admin/objects/author/fields/city');
        $this->client->submitForm('Save', ['field[label]' => 'Town']);
        self::assertSame('Town', $this->registry()->getObject('author')->field('city')->label);
    }

    public function testMakesFieldsUniqueTogetherAndUndoesIt(): void
    {
        $this->createObject('seat', 'Seat', 'Seats');
        $this->addField('seat', 'text', ['name' => 'room', 'label' => 'Room']);
        $this->addField('seat', 'text', ['name' => 'number', 'label' => 'Number']);
        $this->addField('seat', 'password', ['name' => 'code', 'label' => 'Code']);

        $crawler = $this->client->request('GET', '/admin/objects/seat/other');
        // A write-only field cannot be unique.
        self::assertCount(0, $crawler->filter('input[name="unique[fields][]"][value="code"]'));
        $this->client->submitForm('Make unique together', ['unique[fields]' => ['room']]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'Name at least two fields.');

        $this->client->submitForm('Make unique together', ['unique[fields]' => ['room', 'number']]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'unique together');
        self::assertSame([['room', 'number']], $this->registry()->getObject('seat')->uniqueTogether);
        self::assertSelectorTextContains('.md-archived li span', 'Room, Number');

        $this->client->submitForm('Remove');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'no longer unique together');
        self::assertSame([], $this->registry()->getObject('seat')->uniqueTogether);
    }

    public function testOffersTheSettingsOfTheRicherTypes(): void
    {
        $this->createObject('member', 'Member', 'Members');
        $crawler = $this->client->request('GET', '/admin/objects/member/fields/new');
        foreach (['Password', 'Link', 'Phone'] as $type) {
            self::assertStringContainsString($type, $crawler->filter('.md-type-list')->text());
        }

        $this->addField('member', 'password', ['name' => 'secret', 'label' => 'Secret', 'settings' => ['minLength' => '10', 'requireDigit' => '1', 'confirm' => '1']]);
        $this->addField('member', 'boolean', ['name' => 'active', 'label' => 'Active', 'settings' => ['default' => '1', 'display' => 'switch']]);
        $this->addField('member', 'text', ['name' => 'zipcode', 'label' => 'Postal code', 'settings' => ['pattern' => '\d{5}']]);

        $member = $this->registry()->getObject('member');
        self::assertSame(10, $member->field('secret')->settings['minLength']);
        self::assertTrue($member->field('secret')->settings['confirm']);
        self::assertSame('switch', $member->field('active')->settings['display']);
        self::assertTrue($member->field('active')->settings['default']);
        self::assertSame('\d{5}', $member->field('zipcode')->settings['pattern']);

        // A password can neither be searched nor name the records: the admin does not offer it.
        $crawler = $this->client->request('GET', '/admin/objects/member/label-search');
        self::assertCount(0, $crawler->filter('input[name="search[fields][]"][value="secret"]'));
        self::assertCount(0, $crawler->filter('select[name="label_field[field]"] option[value="secret"]'));
    }

    public function testSetsAConditionAndTheFormFollowsIt(): void
    {
        $this->createObject('course', 'Course', 'Courses');
        $this->addField('course', 'select', ['name' => 'kind', 'label' => 'Kind', 'settings' => ['options' => "online | Online\nclassroom | Classroom"]]);
        $this->addField('course', 'text', ['name' => 'room', 'label' => 'Room']);

        $this->client->request('GET', '/admin/objects/course/fields/room?tab=condition');
        self::assertSelectorTextContains('form[name="condition"]', 'kind: online, classroom');
        $this->client->submitForm('Save condition', ['condition[when]' => 'kind', 'condition[values]' => 'classroom']);
        // Back to its tab; the field's facts are on the first one.
        self::assertResponseRedirects('/admin/objects/course/fields/room?tab=condition', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Condition saved.');
        $this->client->request('GET', '/admin/objects/course/fields/room');
        self::assertSelectorTextContains('.md-facts', 'when kind is classroom');
        self::assertSame(['classroom'], $this->registry()->getObject('course')->field('room')->condition?->values);

        // The room's row follows the kind; every row names its field.
        $crawler = $this->client->request('GET', '/o/course/new');
        $room = $crawler->filter('[data-gv-field="room"]');
        self::assertSame('gridview-conditional', $room->attr('data-controller'));
        self::assertSame('kind', $room->attr('data-gridview-conditional-field-value'));
        self::assertSame('["classroom"]', $room->attr('data-gridview-conditional-values-value'));
        self::assertNull($crawler->filter('[data-gv-field="kind"]')->attr('data-controller'));

        // A value the choice never holds is refused, and "Always" removes the condition.
        $this->client->request('GET', '/admin/objects/course/fields/room?tab=condition');
        $this->client->submitForm('Save condition', ['condition[when]' => 'kind', 'condition[values]' => 'webinar']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'never holds webinar');
        $this->client->submitForm('Save condition', ['condition[when]' => '', 'condition[values]' => '']);
        self::assertNull($this->registry()->getObject('course')->field('room')->condition);
    }

    public function testAFieldsPageKeepsTheObjectsSidebarAndShowsOnePartAtATime(): void
    {
        $this->createObject('member', 'Member', 'Members');
        $this->addField('member', 'text', ['name' => 'code', 'label' => 'Code']);

        $crawler = $this->client->request('GET', '/admin/objects/member/fields/code');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-side-nav--page .md-side-nav__item--current', 'Fields');
        self::assertSame(['General', 'Validation', 'Settings', 'Condition', 'Who reads and writes it', 'Advanced'], $crawler->filter('.md-field-tabs a')->each(static fn ($link): string => trim($link->text())));
        self::assertSelectorTextSame('.md-field-tabs a[aria-current="page"]', 'General');
        self::assertSelectorExists('form[name="field"]');
        self::assertSelectorNotExists('form[name="condition"]');

        // A tab it doesn't have shows the first one.
        $this->client->request('GET', '/admin/objects/member/fields/code?tab=nothing');
        self::assertSelectorTextSame('.md-field-tabs a[aria-current="page"]', 'General');
        $this->client->request('GET', '/admin/objects/member/fields/code?tab=condition');
        self::assertSelectorExists('form[name="condition"]');
        self::assertSelectorNotExists('form[name="field"]');
    }

    public function testEditsTheSettingsOfAField(): void
    {
        $this->createObject('member', 'Member', 'Members');
        $this->addField('member', 'text', ['name' => 'code', 'label' => 'Code', 'settings' => ['maxLength' => '10', 'pattern' => '[A-Z]+']]);

        $crawler = $this->client->request('GET', '/admin/objects/member/fields/code?tab=validation');
        // The length shapes the column: shown, not editable.
        self::assertSame('disabled', $crawler->filter('input[name="field_validation[settings][maxLength]"]')->attr('disabled'));
        self::assertSame('[A-Z]+', $crawler->filter('input[name="field_validation[settings][pattern]"]')->attr('value'));

        $this->client->submitForm('Save validation', ['field_validation[settings][pattern]' => '[A-Z0-9]+', 'field_validation[settings][patternMessage]' => 'Capitals and digits.']);
        self::assertResponseRedirects('/admin/objects/member/fields/code?tab=validation', 303);
        $settings = $this->registry()->getObject('member')->field('code')->settings;
        self::assertSame('[A-Z0-9]+', $settings['pattern']);
        self::assertSame(10, $settings['maxLength']);

        $this->client->followRedirect();
        $this->client->submitForm('Save validation', ['field_validation[settings][pattern]' => '[A-Z']);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'not a valid regular expression');
        // Refused, its own tab again.
        self::assertSelectorTextSame('.md-field-tabs a[aria-current="page"]', 'Validation');

        // The other settings are on their own tab, saved apart: the pattern stays.
        $crawler = $this->client->request('GET', '/admin/objects/member/fields/code?tab=settings');
        self::assertCount(1, $crawler->filter('input[name="field_settings[settings][multiline]"]'));
        self::assertCount(0, $crawler->filter('input[name="field_settings[settings][pattern]"]'));
        $this->client->submitForm('Save settings');
        self::assertResponseRedirects('/admin/objects/member/fields/code?tab=settings', 303);
        self::assertSame('[A-Z0-9]+', $this->registry()->getObject('member')->field('code')->settings['pattern']);
    }

    public function testManagesViewsFromTheUi(): void
    {
        $this->createObject('author', 'Author', 'Authors');
        $this->addField('author', 'text', ['name' => 'full_name', 'label' => 'Full name']);
        $this->addField('author', 'text', ['name' => 'city', 'label' => 'City']);

        $crawler = $this->client->request('GET', '/admin/objects/author/views');
        // Its type first, then its definition.
        $crawler = $this->client->click($crawler->selectLink('Add a view')->link());
        self::assertSame(['Grid', 'Form'], $crawler->filter('.md-type-list__card strong')->each(static fn ($type): string => $type->text()));
        $crawler = $this->client->click($crawler->filter('.md-type-list__card')->eq(1)->link());
        self::assertSelectorTextContains('label[for=view_source]', 'Layout (HTML)');
        self::assertCount(0, $crawler->filter('[name="view[kind]"]'));
        self::assertSelectorTextContains('main form', '{full_name} {city}');
        $this->client->submitForm('Save', ['view[name]' => 'main', 'view[source]' => '<div class="grid">{city}<script>alert(1)</script></div>']);
        self::assertResponseRedirects('/admin/objects/author/views', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'View "main" created.');

        $view = $this->registry()->getObject('author')->view(ViewKind::Form);
        self::assertSame('main', $view?->name);
        self::assertSame('<div class="grid">{city}</div>', $view->source);

        // A layout error shows on the form, nothing is saved.
        $this->client->click($this->client->getCrawler()->filter('a[href="/admin/objects/author/views/form/main"]')->link());
        $this->client->submitForm('Save', ['view[source]' => '{nickname}']);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'object "author" has no field "nickname"');
        self::assertSame('<div class="grid">{city}</div>', $this->registry()->getObject('author')->view(ViewKind::Form)?->source);

        $this->client->submitForm('Delete');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'View "main" deleted.');
        self::assertSame([], $this->registry()->getObject('author')->views);
    }

    public function testManagesGridViewsFromTheUi(): void
    {
        $this->createObject('author', 'Author', 'Authors');
        $this->addField('author', 'text', ['name' => 'full_name', 'label' => 'Full name']);
        $this->addField('author', 'text', ['name' => 'city', 'label' => 'City']);

        $this->client->request('GET', '/admin/objects/author/views/new/grid');
        // Every error of the definition at once, on the input.
        $this->client->submitForm('Save', ['view[name]' => 'list', 'view[source]' => "columns: [nickname]\npage_size: 0"]);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'Column #1: object "author" has no field "nickname".');
        self::assertAnySelectorTextContains('.gv-form-error', '"page_size" must be an integer from 1 to 500.');

        $definition = "columns:\n  - { field: city, label: Town }\n  - full_name";
        $this->client->submitForm('Save', ['view[name]' => 'list', 'view[source]' => $definition]);
        self::assertResponseRedirects('/admin/objects/author/views', 303);
        self::assertSame(['city', 'full_name'], array_map(static fn ($column): string => $column->key, $this->registry()->getObject('author')->view(ViewKind::Grid)->grid->columns ?? []));

        $crawler = $this->client->request('GET', '/admin/objects/author/views/grid/list');
        self::assertSelectorTextContains('main label', 'Grid definition (YAML)');
        self::assertSame($definition, $crawler->filter('textarea[name="view[source]"]')->text(null, false));
        self::assertSame('/o/author/grid/list', $crawler->filter('.md-facts a')->attr('href'));
    }

    public function testShowsAndRepairsTableDrift(): void
    {
        $this->createObject('author', 'Author', 'Authors');
        $this->addField('author', 'text', ['name' => 'full_name', 'label' => 'Full name']);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('ALTER TABLE data.c_author DROP COLUMN full_name');
        $connection->executeStatement('ALTER TABLE data.c_author ADD legacy TEXT');

        $this->client->request('GET', '/admin/objects/author/other');
        self::assertSelectorTextContains('.md-sql', 'ADD full_name');
        self::assertSelectorTextContains('main', 'Column "legacy" is not defined in the metadata: not dropped.');

        $this->client->submitForm('Apply');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', '2 changes applied to the table.');
        self::assertSelectorNotExists('.md-sql');
    }

    public function testTheNewObjectPageLeadsBackNextToItsTitle(): void
    {
        $this->client->request('GET', '/admin/objects/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-page__header h1', 'New object');
        self::assertSelectorTextContains('.md-page__header .md-page__actions a.gv-btn.md-btn-plain[href="/admin/objects/list"]', 'Return to Objects');
    }

    public function testTheObjectHasAPageForEachEntryOfItsSidebar(): void
    {
        $this->createObject('book', 'Book', 'Books');

        // The object's address leads to its fields.
        $this->client->request('GET', '/admin/objects/book');
        self::assertResponseRedirects('/admin/objects/book/fields');

        $crawler = $this->client->request('GET', '/admin/objects/book/fields');
        self::assertResponseIsSuccessful();
        // No field of its own yet: the system's, at the bottom, the system fields first.
        self::assertSelectorTextContains('main', 'No fields of its own yet');
        self::assertSame(
            ['active', 'listed', 'visible', 'id', 'created_at', 'updated_at', 'created_by', 'deleted_at', 'sort'],
            $crawler->filter('.md-table__system td:nth-child(2) code')->each(static fn ($code): string => $code->text()),
        );
        self::assertSame(3, $crawler->filter('.md-table__system a[href^="/admin/objects/book/fields/"]')->count());
        // A system field's page changes its label and settings: no restriction, rename nor archive.
        $this->client->request('GET', '/admin/objects/book/fields/active');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="field"]');
        self::assertSelectorNotExists('form[name="rename"], .md-delete-form');
        $crawler = $this->client->request('GET', '/admin/objects/book/fields');
        // The sidebar: each page, how many fields and views there are (none yet), this one current;
        // Portal for whoever holds admin.portal (a super admin here).
        self::assertSame(
            [['/admin/objects/book/fields', 'Fields 0', 'page'], ['/admin/objects/book/views', 'Views 0', null], ['/admin/objects/book/grids', 'Grids', null], ['/admin/objects/book/label-search', 'Label & Search', null], ['/admin/objects/book/other', 'Other', null], ['/admin/objects/book/portal', 'Portal', null]],
            $crawler->filter('.md-side-nav--page a')->each(static fn ($link): array => [$link->attr('href'), preg_replace('/\s+/', ' ', trim($link->text())), $link->attr('aria-current')]),
        );
        // Next to the title: the way back, then the records, rightmost.
        self::assertSame(['Return to Objects', 'Propose a dashboard', 'Show records'], $crawler->filter('.md-page__header .md-page__actions')->first()->filter('a')->each(static fn ($link): string => trim($link->text())));
        // Each page holds its part only.
        self::assertSelectorNotExists('form[name="labels"]');
        foreach (['views' => 'a[href="/admin/objects/book/views/new"]', 'grids' => 'form[name="gv_ui_settings"]', 'label-search' => 'form[name="labels"]', 'other' => 'form[name="rename"]'] as $page => $selector) {
            $this->client->request('GET', '/admin/objects/book/'.$page);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists($selector);
            self::assertSelectorExists(\sprintf('.md-side-nav--page a[aria-current="page"][href="/admin/objects/book/%s"]', $page));
        }
        self::assertSelectorNotExists('.md-table');

        // A change comes back to its page.
        $crawler = $this->client->request('GET', '/admin/objects/book/label-search');
        $this->client->submit($crawler->filter('form[name="labels"]')->form());
        self::assertResponseRedirects('/admin/objects/book/label-search', 303);
    }

    public function testTheObjectsListCountsTheirRecords(): void
    {
        $this->createObject('book', 'Book', 'Books');
        $this->addField('book', 'text', ['name' => 'title', 'label' => 'Title']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('book', ['title' => 'Dune']));
        $records->create(new RecordInput('book', ['title' => 'Emma']));
        $gone = $records->create(new RecordInput('book', ['title' => 'Gone']));
        $records->delete('book', $gone->id);

        $crawler = $this->client->request('GET', '/admin/objects/list');

        // Fields, records (the deleted one left out), the way to them.
        $row = $crawler->filter('tr:contains("Books")');
        self::assertSame(['1', '2'], $row->filter('td.md-table__number')->each(static fn ($cell): string => trim($cell->text())));
        self::assertSame('/o/book', $row->selectLink('Show records')->attr('href'));
    }

    public function testTheAdminsEntryPointOpensTheObjectsList(): void
    {
        $this->client->request('GET', '/admin');

        self::assertResponseRedirects('/admin/objects/list', 302);
    }

    public function testTheAdminsPagesShareASidebarAndEachOffersToAdd(): void
    {
        $crawler = $this->client->request('GET', '/admin/objects/list');

        self::assertResponseIsSuccessful();
        // Every section the super admin may open, Objects first and current.
        self::assertSame(
            ['Objects', 'Forms', 'Views', 'Dashboards', 'Translations', 'Navigation', 'Blocks', 'Packages', 'Members', 'Roles & Permissions', 'Workflows', 'History', 'API', 'Settings'],
            // Its entries: links, and Translations, which opens to the objects' texts.
            $crawler->filter('.md-side-nav__section[open] > .md-side-nav__section-body > a, .md-side-nav__section-body > details > summary')->each(static fn ($link): string => trim($link->text())),
        );
        self::assertSelectorTextSame('.md-side-nav .md-side-nav__item--current', 'Objects');
        // Objects opens to its List and its Groups, the List current.
        self::assertSame(['List', 'Groups'], $crawler->filter('details.md-side-nav__group[open] .md-side-nav__child')->each(static fn ($link): string => trim($link->text())));
        self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', 'List');
        // No buttons to the other sections over the list any more: its own "Add" only.
        self::assertSame(['Add object'], $crawler->filter('.md-page__header a.gv-btn')->each(static fn ($link): string => trim($link->text())));

        foreach ([
            '/admin/objects/groups' => ['Objects', 'Add group', '#add-group'],
            '/admin/forms' => ['Forms', 'Add form', '/admin/forms/new'],
            '/admin/views' => ['Views', 'Add view', '/admin/views/new'],
            '/admin/dashboards' => ['Dashboards', 'Add dashboard', '/admin/dashboards/new'],
            '/admin/navigation' => ['Navigation', 'Add section', '#add-section'],
            '/admin/packages' => ['Packages', 'Add package', '/admin/packages/install'],
            '/admin/members' => ['Members', 'Add member', '/admin/members/invitations'],
            '/admin/roles' => ['Roles & Permissions', 'Add role', '/admin/roles/new'],
            '/admin/workflows' => ['Workflows', 'Add workflow', '/admin/workflows/new'],
            '/admin/api-keys' => ['API', 'Add key', '#add-key'],
        ] as $url => [$current, $add, $href]) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextSame('.md-side-nav .md-side-nav__item--current', $current);
            self::assertSame($href, $crawler->filter(\sprintf('.md-page__header a.gv-btn-primary:contains("%s")', $add))->attr('href'), $url);
            if (str_starts_with($href, '#')) {
                self::assertSelectorExists($href);
            }
            self::assertSelectorNotExists('main a:contains("← Objects")');
        }
        foreach (['/admin/translations' => 'Translations', '/admin/texts' => 'Translations', '/admin/history' => 'History'] as $url => $current) {
            $this->client->request('GET', $url);
            if ($this->client->getResponse()->isRedirect()) {
                $this->client->followRedirect();
            }
            self::assertSelectorTextSame('.md-side-nav .md-side-nav__item--current', $current);
        }
    }

    private function createObject(string $name, string $singular, string $plural): void
    {
        $this->client->request('GET', '/admin/objects/new');
        $this->client->submitForm('Create', ['object[name]' => $name, 'object[labelSingular]' => $singular, 'object[labelPlural]' => $plural]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function addField(string $object, string $type, array $values): void
    {
        $crawler = $this->client->request('GET', \sprintf('/admin/objects/%s/fields/new/%s', $object, $type));
        $form = $crawler->selectButton('Create')->form();
        $data = $form->getPhpValues();
        self::assertIsArray($data['field']);
        foreach ($values as $key => $value) {
            if ('settings' === $key && \is_array($value)) {
                $data['field']['settings'] = $value + (\is_array($data['field']['settings'] ?? null) ? $data['field']['settings'] : []);
            } elseif (true === $value) {
                $data['field'][$key] = '1';
            } else {
                $data['field'][$key] = $value;
            }
        }
        $this->client->request('POST', $form->getUri(), $data);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }
}
