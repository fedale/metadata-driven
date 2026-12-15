<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Workflow;

use App\Module\Workflow\Application\Definition\DefinitionParser;
use App\Module\Workflow\Application\PathCatalog;
use App\Tests\Support\CreatesRelatedObjects;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PathCatalogTest extends KernelTestCase
{
    use CreatesRelatedObjects;

    public function testOffersThePathsTheDefinitionCanRead(): void
    {
        self::createRelatedObjects(self::getContainer());
        $paths = self::getContainer()->get(PathCatalog::class)->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: updated, object: pet, when: after }
            steps:
              - key: check
                type: if
                branches:
                  - when: { field: $trigger.record.name, op: empty }
                    steps: [{ key: visit, type: upsert_record, object: visit, match: notes, values: { notes: x } }]
              - { key: ok, type: filter, when: { field: $trigger.record.name, op: not_empty } }
              - { key: no, type: refuse, message: no }
            YAML));

        self::assertSame(['$trigger.object', '$trigger.action', '$trigger.record.id', '$trigger.record.name', '$trigger.record.owner', '$trigger.record.active', '$trigger.record.listed', '$trigger.record.visible', '$trigger.before.id', '$trigger.before.name', '$trigger.before.owner', '$trigger.before.active', '$trigger.before.listed', '$trigger.before.visible', '$trigger.changed'], $paths['trigger']);
        self::assertContains('$today', $paths['context']);
        self::assertSame(['check' => ['check.branch'], 'visit' => ['visit.id', 'visit.notes', 'visit.pet', 'visit.active', 'visit.listed', 'visit.visible', 'visit.created'], 'ok' => ['ok.passed']], $paths['steps']);
    }

    public function testAManualTriggerOffersTheInputsOfItsForm(): void
    {
        self::createRelatedObjects(self::getContainer());
        $paths = self::getContainer()->get(PathCatalog::class)->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: manual, object: pet, label: Rename, form: [{ name: name, label: Name, type: text }] }
            steps: [{ key: no, type: refuse, message: no }]
            YAML));

        self::assertSame(['$trigger.object', '$trigger.action', '$trigger.record.id', '$trigger.record.name', '$trigger.record.owner', '$trigger.record.active', '$trigger.record.listed', '$trigger.record.visible', '$trigger.input.name'], $paths['trigger']);
    }

    public function testACalledWorkflowOffersItsInputAndACallerWhatItReturns(): void
    {
        self::createRelatedObjects(self::getContainer());
        $catalog = self::getContainer()->get(PathCatalog::class);
        $paths = $catalog->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: called, input: [{ name: owner, type: text }] }
            steps: [{ key: back, type: return, values: { name: x } }]
            YAML));
        self::assertSame(['$trigger.input.owner'], $paths['trigger']);
        self::assertSame([], $paths['steps']);

        // A caller of a workflow there is not: nothing it returns (SubWorkflowsTest for one that is).
        $paths = $catalog->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: manual, object: pet, label: Go }
            steps: [{ key: naming, type: run_workflow, workflow: Nobody }]
            YAML));
        self::assertSame([], $paths['steps']);
    }

    public function testASearchAndAnIteratorOfferTheirRecords(): void
    {
        self::createRelatedObjects(self::getContainer());
        $paths = self::getContainer()->get(PathCatalog::class)->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: manual, object: person, label: Pets }
            steps:
              - { key: pets, type: search_records, object: pet }
              - { key: each, type: iterator, items: '{{ pets.records }}', steps: [{ key: no, type: refuse, message: no }] }
            YAML));

        self::assertSame([
            'pets' => ['pets.records', 'pets.count', 'pets.total', 'pets.first.id', 'pets.first.name', 'pets.first.owner', 'pets.first.active', 'pets.first.listed', 'pets.first.visible'],
            'each' => ['each.item', 'each.item.id', 'each.item.name', 'each.item.owner', 'each.item.active', 'each.item.listed', 'each.item.visible', 'each.index', 'each.count'],
        ], $paths['steps']);
    }

    public function testARunOnAWholeSelectionOffersItsRecords(): void
    {
        self::createRelatedObjects(self::getContainer());
        $paths = self::getContainer()->get(PathCatalog::class)->paths((new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: manual, object: pet, label: All, selection: all }
            steps: [{ key: each, type: iterator, items: '{{ $trigger.records }}', steps: [{ key: no, type: refuse, message: no }] }]
            YAML));

        self::assertSame(['$trigger.object', '$trigger.action', '$trigger.records'], $paths['trigger']);
        self::assertSame(['each.item', 'each.item.id', 'each.item.name', 'each.item.owner', 'each.item.active', 'each.item.listed', 'each.item.visible', 'each.index', 'each.count'], $paths['steps']['each']);
    }

    public function testWithoutADefinitionTheRootsOnly(): void
    {
        $paths = self::getContainer()->get(PathCatalog::class)->paths(null);

        self::assertSame(['$trigger.object', '$trigger.action', '$trigger.record.id', '$trigger.changed'], $paths['trigger']);
        self::assertSame([], $paths['steps']);
    }
}
