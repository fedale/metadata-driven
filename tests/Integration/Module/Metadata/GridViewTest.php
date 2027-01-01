<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Metadata;

use App\Module\Metadata\Contract\Dto\GridBoardDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\MessageTranslator;
use App\Tests\Support\CreatesAccountObject;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\CreatesRegistrationForm;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Grid views: compiled when saved, checked against the object, read back from the metadata.
 */
final class GridViewTest extends KernelTestCase
{
    use CreatesAccountObject;
    use CreatesPetObject;
    use CreatesRegistrationForm;

    protected function setUp(): void
    {
        self::createPetObject(self::getContainer());
    }

    public function testCompilesTheDefinition(): void
    {
        $source = <<<'YAML'
            # Kept as written, comments included.
            columns:
              - name
              - { field: species, label: Kind, renderer: badge, options: { tones: { dog: success } } }
              - { name: tag, template: '{name} #{chip_code}', sortable: false }
              - { field: weight, hidden: true, filter: false }
            sort: { name: asc, created_at: desc }
            page_size: 50
            YAML;
        $this->manager()->saveView('pet', ViewKind::Grid, 'main', $source);

        $view = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid);
        self::assertNotNull($view);
        self::assertSame($source, $view->source);
        $grid = $view->grid;
        self::assertNotNull($grid);
        self::assertSame(['name', 'species', 'tag', 'weight'], array_map(static fn ($column): string => $column->key, $grid->columns));
        self::assertSame(['name' => 'asc', 'created_at' => 'desc'], $grid->sort);
        self::assertSame(50, $grid->pageSize);

        $species = $grid->column('species');
        self::assertNotNull($species);
        self::assertSame(['species', 'Kind', 'badge', ['tones' => ['dog' => 'success']]], [$species->field, $species->label, $species->renderer, $species->options]);
        $tag = $grid->column('tag');
        self::assertTrue($tag?->isVirtual());
        self::assertSame(['name', 'chip_code'], $tag->sources);
        self::assertFalse($tag->sortable);
        self::assertTrue($grid->column('weight')?->hidden);
        self::assertFalse($grid->column('weight')->filter);
    }

    public function testReportsEveryErrorOfTheDefinition(): void
    {
        self::createAccountObject(self::getContainer());
        $errors = $this->errorsOf('account', <<<'YAML'
            columns:
              - nickname
              - password
              - { field: website, renderer: sparkle }
              - { field: website }
              - { field: username, renderer: truncate, options: { length: 0, width: 3 } }
              - { name: website, template: '{username}' }
              - { name: full, template: 'no tokens here' }
              - { name: owner, template: '{password}' }
              - { field: username, name: x, template: '{phone}' }
              - { field: active, hidden: yes please }
            sort: { website: sideways, nickname: asc }
            page_size: 0
            colour: blue
            YAML);

        self::assertSame([
            '(grid): unknown key "colour" (allowed: columns, sort, page_size, board, options).',
            'Column #1: object "account" has no field "nickname".',
            'Column #2: "password" is write-only: it cannot be shown.',
            'Column #3: "renderer" must be one of badge, date, truncate.',
            'Column "website" is listed twice.',
            'Column #5: unknown option "width" of renderer truncate (allowed: length).',
            'Column #5: "length" must be an integer from 1 to 1000.',
            'Column "website": "website" is a field of "account": a virtual column needs a name of its own.',
            'Column "full": the template places no {field}.',
            'Column "owner": "password" is write-only: it cannot be shown.',
            'Column #9: a field column takes "field"; a virtual column takes "name" and "template", not both.',
            'Column #10: "hidden" must be true or false.',
            '"sort": the direction of "website" must be asc or desc.',
            '"sort": "nickname" is no sortable column of the grid (nor created_at, updated_at).',
            '"page_size" must be an integer from 1 to 500.',
        ], $errors);
    }

    public function testAColumnSaysWhenItFolds(): void
    {
        self::createRegistrationForm(self::getContainer());
        $this->manager()->saveView('phone', ViewKind::Grid, 'main', "columns:\n  - { field: number, priority: 0 }");
        $view = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('phone')->view(ViewKind::Grid);
        self::assertSame(0, $view?->grid?->column('number')?->priority);

        foreach (['-1', '101', 'high'] as $priority) {
            self::assertSame(['Column #1: "priority" must be an integer from 0 to 100.'], $this->errorsOf('phone', "columns:\n  - { field: number, priority: $priority }"));
        }
    }

    public function testAVirtualColumnLeavesRelationsOutAndTheYamlIsChecked(): void
    {
        self::createRegistrationForm(self::getContainer());

        self::assertSame(['Column "line": {profile} is a relation: show it in a column of its own.'], $this->errorsOf('phone', "columns:\n  - { name: line, template: '{number} {profile}' }"));
        self::assertSame(['"columns" must be a non-empty list.'], $this->errorsOf('pet', 'columns: []'));
        self::assertStringStartsWith('Invalid YAML: ', $this->errorsOf('pet', 'columns: [name')[0]);
    }

    public function testCompilesTheBoard(): void
    {
        $this->manager()->createField('pet', 'cost_in', 'currency', 'Cost in');
        $view = $this->boardOf("columns: [name]\nboard: { group_by: species, title: name, total: { field: weight, by: cost_in }, default: true }");
        self::assertEquals(new GridBoardDto('species', 'name', 'weight', 'cost_in', true), $view);
        // The lanes are enough, and need no column of their own.
        self::assertEquals(new GridBoardDto('species'), $this->boardOf("columns: [name]\nboard: { group_by: species }"));
        self::assertNull($this->boardOf('columns: [name]'));
        // A number may be computed.
        $this->manager()->createField('pet', 'double', 'formula', 'Double', settings: ['expression' => '{weight} * 2', 'returns' => 'number']);
        self::assertSame('double', $this->boardOf("columns: [name]\nboard: { group_by: species, total: { field: double } }")?->totalField);
    }

    public function testChecksTheBoard(): void
    {
        $this->manager()->createField('pet', 'caption', 'formula', 'Caption', settings: ['expression' => '{name}', 'returns' => 'text']);
        $this->manager()->createField('pet', 'breed', 'select', 'Breed', settings: ['options' => array_map(static fn (int $i): array => ['value' => 'b'.$i, 'label' => 'Breed '.$i], range(1, 21))]);

        self::assertSame([
            '"board": unknown key "lanes" (allowed: group_by, title, total, default).',
            '"board": "group_by" must be a select or status field of "pet".',
            '"board": "title" must be a column of the grid.',
            '"board": "total" must be a map whose "field" is a number of "pet".',
            '"board": "default" must be true or false.',
        ], $this->errorsOf('pet', "columns: [name]\nboard: { group_by: vaccinated, title: species, total: { field: caption }, default: 1, lanes: 3 }"));
        self::assertSame([
            '"board": "breed" has 21 values, and a board at most 20 lanes.',
            '"board.total": unknown key "per" (allowed: field, by).',
            '"board": the "by" of "total" must be a currency or select field of "pet".',
        ], $this->errorsOf('pet', "columns: [name]\nboard: { group_by: breed, total: { field: age, by: name, per: 1 } }"));
        self::assertSame(['"board" must be a map with at least "group_by".'], $this->errorsOf('pet', "columns: [name]\nboard: species"));
        self::assertSame(['"board": "group_by" must be a select or status field of "pet".'], $this->errorsOf('pet', "columns: [name]\nboard: { default: true }"));
    }

    public function testCompilesTheOptionsOfTheGrid(): void
    {
        $this->manager()->saveView('pet', ViewKind::Grid, 'main', <<<'YAML'
            columns: [name]
            options:
              show_export: false
              page_select_from: 5
              page_sizes: [10, 50]
              renderer: card
              renderers: [table, card]
              empty_text: No pets
              caption: { en: Pets, it: Animali }
            YAML);
        $grid = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid)?->grid;
        self::assertSame([
            'show_export' => false,
            'page_select_from' => 5,
            'page_sizes' => '10, 50',
            'renderer' => 'card',
            'renderers' => 'table, card',
            'empty_text' => '{"en":"No pets"}',
            'caption' => '{"en":"Pets","it":"Animali"}',
        ], $grid?->options);

        // None is nothing to keep.
        $this->manager()->saveView('pet', ViewKind::Grid, 'main', "columns: [name]\noptions:");
        self::assertSame([], self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid)?->grid?->options);
    }

    public function testChecksTheOptionsOfTheGrid(): void
    {
        $errors = $this->errorsOf('pet', <<<'YAML'
            columns: [name]
            options:
              page_size: 10
              colour: red
              show_export: 0
              page_select_from: 1
              pagination_mode: endless
              page_sizes: [10, 501]
              renderers: [table, tiles]
              empty_text: { pt: Nada }
              caption: [a]
              responsive:
            YAML);
        self::assertSame('"options": "page_size" is a key of the view: write it next to "columns".', $errors[0]);
        self::assertStringStartsWith('"options": unknown key "colour" (allowed: page_sizes, pagination_mode, ', $errors[1]);
        self::assertSame([
            '"options": "show_export": must be true or false.',
            '"options": "page_select_from": must be an integer from 2 to 1000.',
            '"options": "pagination_mode": must be one of numeric, infinite.',
            '"options": "page_sizes": Enter up to 10 numbers between 1 and 500, separated by commas.',
            '"options": "renderers": Choose among: table, card, list, board.',
            '"options": "empty_text": Write a text of up to 200 characters per language (en, it, fr, es, de).',
            '"options": "caption": Write a text of up to 200 characters per language (en, it, fr, es, de).',
            '"options": "responsive": must be true or false.',
        ], \array_slice($errors, 2));

        self::assertSame(['"options" must be a map of settings of the grid.'], $this->errorsOf('pet', "columns: [name]\noptions: [show_export]"));
        self::assertSame(['"options": "renderer" is a board, and the view has none.'], $this->errorsOf('pet', "columns: [name]\noptions: { renderer: board }"));
        self::assertSame(['"options": "renderer" and the "default" of "board" both say how the grid opens: keep one.'], $this->errorsOf('pet', "columns: [name]\nboard: { group_by: species, default: false }\noptions: { renderer: board }"));
    }

    private function boardOf(string $source): ?GridBoardDto
    {
        $this->manager()->saveView('pet', ViewKind::Grid, 'main', $source);

        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid)?->grid?->board;
    }

    public function testTheOptionsOfARendererAreCheckedInTheLanguageOfThePage(): void
    {
        self::createAccountObject(self::getContainer());
        try {
            $this->manager()->saveView('account', ViewKind::Grid, 'main', "columns:\n  - { field: username, renderer: truncate, options: { length: 0, width: 3 } }");
            self::fail('The definition is invalid.');
        } catch (MetadataInputInvalid $e) {
            self::assertSame([
                'Colonna #1: opzione sconosciuta "width" del renderer truncate (ammesse: length).',
                'Colonna #1: "length" deve essere un numero intero da 1 a 1000.',
            ], self::getContainer()->get(MessageTranslator::class)->transAll($e->errors['source'], 'it'));
        }
    }

    /**
     * @return list<string> the errors in English
     */
    private function errorsOf(string $object, string $source): array
    {
        try {
            $this->manager()->saveView($object, ViewKind::Grid, 'main', $source);
        } catch (MetadataInputInvalid $e) {
            return array_map(strval(...), $e->errors['source']);
        }
        self::fail('The definition is invalid.');
    }

    private function manager(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
