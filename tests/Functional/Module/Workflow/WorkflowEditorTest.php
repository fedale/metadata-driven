<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Workflow;

use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Module\Workflow\UI\Component\WorkflowEditor;
use App\Tests\Support\CreatesRelatedObjects;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The visual editor of a workflow's draft (a live component): steps added, moved and set, the
 * draft activated or its problems shown by step, the test.
 */
final class WorkflowEditorTest extends WebTestCase
{
    use CreatesRelatedObjects;
    use InteractsWithLiveComponents;
    use SignsIn;

    private const string WELCOME = <<<'YAML'
        # A comment the visual editor will not keep.
        trigger: { on: created, object: person, when: after }
        steps:
          - { key: pet, type: create_record, object: pet, values: { name: 'Pet of {{ $trigger.record.full_name }}' } }
        YAML;

    private KernelBrowser $client;

    private string $id;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createRelatedObjects(self::getContainer());
        $this->id = self::getContainer()->get(WorkflowManager::class)->create('Welcome', null, self::WELCOME)->getId()->toRfc4122();
    }

    public function testBuildsTheStepsAndActivatesThem(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor();
        self::assertStringContainsString('Create a record', (string) $editor->render());

        $editor->call('addStep', ['at' => 'steps', 'type' => 'filter'])
            ->set('model.steps.1.when.tests.0.field', '$trigger.record.city')
            ->set('model.steps.1.when.tests.0.op', 'not_empty')
            ->call('moveStep', ['at' => 'steps.1', 'by' => -1])
            ->call('addValue', ['at' => 'steps.1'])
            ->set('model.steps.1.values.1.field', 'owner')
            ->set('model.steps.1.values.1.value', '{{ $trigger.record.id }}');
        // The filter is first now, the pet second.
        $html = (string) $editor->render();
        self::assertStringContainsString('data-model="model.steps.0.key" value="filter_1"', $html);
        self::assertStringContainsString('data-model="model.steps.1.key" value="pet"', $html);

        $editor->call('activate');
        self::assertSame(303, $editor->response()->getStatusCode());

        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Welcome');
        self::assertNotNull($workflow);
        $source = self::getContainer()->get(WorkflowManager::class)->activeVersion($workflow)?->getSource();
        self::assertStringNotContainsString('# A comment', (string) $source);

        // It runs: a person with a city gets a pet, owned.
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('person', ['full_name' => 'Ada', 'city' => 'Pisa']));
        $this->client->request('GET', '/o/pet');
        self::assertSelectorTextContains('table', 'Pet of Ada');
    }

    public function testTheTriggerIsChosenFromCards(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()->set('model.trigger.on', 'updated')->set('model.trigger.fields', ['city']);
        $page = $editor->render()->crawler();
        self::assertSame(['record', 'webhook', 'schedule', 'called', 'manual'], $page->filter('.md-wf-kind')->extract(['data-live-kind-param']));
        self::assertSame(['record'], $page->filter('.md-wf-kind[aria-pressed="true"]')->extract(['data-live-kind-param']));
        self::assertSame(['created', 'updated', 'created_or_updated', 'deleted', 'transitioned'], $page->filter('[data-model="model.trigger.on"] option')->extract(['value']));

        // The card chosen already changes nothing.
        $editor->call('pickTrigger', ['kind' => 'record']);
        self::assertSame('updated', $this->trigger($editor)['on']);

        $editor->call('pickTrigger', ['kind' => 'schedule']);
        $page = $editor->render()->crawler();
        self::assertSame(['schedule'], $page->filter('.md-wf-kind[aria-pressed="true"]')->extract(['data-live-kind-param']));
        self::assertCount(1, $page->filter('[data-model="model.trigger.cron"]'));
        self::assertCount(0, $page->filter('[data-model="model.trigger.on"], [data-model="model.trigger.object"], [data-model="model.trigger.when"]'));

        foreach (['webhook', 'called', 'manual'] as $kind) {
            $editor->call('pickTrigger', ['kind' => $kind]);
            self::assertSame($kind, $this->trigger($editor)['on']);
        }
        // Neither a card that is none, nor one of the console's.
        foreach (['nonsense', 'member_added'] as $kind) {
            $editor->call('pickTrigger', ['kind' => $kind]);
            self::assertSame('manual', $this->trigger($editor)['on']);
        }

        // Back to the record's: the event and the fields it had.
        $editor->call('pickTrigger', ['kind' => 'record']);
        self::assertSame('updated', $this->trigger($editor)['on']);
        self::assertSame(['city'], $this->trigger($editor)['fields']);
    }

    public function testSavesTheTriggerOfTheChosenCard(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->editor()->call('pickTrigger', ['kind' => 'schedule'])->set('model.trigger.cron', '0 8 * * 1')->call('save');

        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Welcome');
        self::assertNotNull($workflow);
        $source = (string) self::getContainer()->get(WorkflowManager::class)->draft($workflow)?->getSource();
        self::assertStringContainsString("'on': schedule", $source);
        self::assertStringContainsString("cron: '0 8 * * 1'", $source);
        self::assertStringNotContainsString('object: person', $source);
    }

    public function testAManualTriggerHasALabelAndAForm(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()
            ->set('model.trigger.on', 'manual')
            ->set('model.trigger.label', 'Give a pet')
            ->call('addInput')
            ->set('model.trigger.form.0.name', 'kind')
            ->set('model.trigger.form.0.label', 'Kind')
            ->set('model.trigger.form.0.type', 'select')
            ->set('model.trigger.form.0.options', 'cat, dog')
            ->set('model.steps.0.values.0.value', '{{ $trigger.input.kind }} of {{ $trigger.record.full_name }}');
        $html = (string) $editor->render();
        self::assertStringContainsString('data-model="model.trigger.form.0.options"', $html);
        self::assertStringNotContainsString('data-model="model.trigger.when"', $html);

        $editor->call('activate');
        self::assertSame(303, $editor->response()->getStatusCode());
        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Welcome');
        self::assertNotNull($workflow);
        self::assertStringContainsString("options:\n        - cat\n        - dog", (string) self::getContainer()->get(WorkflowManager::class)->activeVersion($workflow)?->getSource());
    }

    public function testBuildsASearchAndAnIteratorOverItsRecords(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()
            ->call('removeStep', ['at' => 'steps.0'])
            ->call('addStep', ['at' => 'steps', 'type' => 'search_records'])
            ->set('model.steps.0.object', 'pet')
            ->call('addWhere', ['at' => 'steps.0'])
            ->set('model.steps.0.where.0.field', 'name')
            ->set('model.steps.0.where.0.op', 'not_empty')
            ->set('model.steps.0.limit', '20')
            ->call('addStep', ['at' => 'steps', 'type' => 'iterator'])
            ->set('model.steps.1.items', '{{ search_records_1.records }}')
            ->call('addStep', ['at' => 'steps.1.steps', 'type' => 'filter'])
            ->set('model.steps.1.steps.0.when.tests.0.field', 'iterator_1.item.name')
            ->set('model.steps.1.steps.0.when.tests.0.op', 'not_empty');
        self::assertStringContainsString('data-model="model.steps.1.steps.0.key" value="filter_1"', (string) $editor->render());

        $editor->call('activate');
        self::assertSame(303, $editor->response()->getStatusCode());
        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Welcome');
        self::assertNotNull($workflow);
        $source = (string) self::getContainer()->get(WorkflowManager::class)->activeVersion($workflow)?->getSource();
        self::assertStringContainsString('limit: 20', $source);
        self::assertStringContainsString("items: '{{ search_records_1.records }}'", $source);
    }

    public function testBuildsACalledWorkflowAndItsCaller(): void
    {
        self::signInAsSuperAdmin($this->client);
        $called = $this->editor()
            ->set('model.trigger.on', 'called')
            ->call('addInput')
            ->set('model.trigger.form.0.name', 'owner')
            ->call('removeStep', ['at' => 'steps.0'])
            ->call('addStep', ['at' => 'steps', 'type' => 'return'])
            ->call('addValue', ['at' => 'steps.0'])
            ->set('model.steps.0.values.0.field', 'name')
            ->set('model.steps.0.values.0.value', 'Pet of {{ $trigger.input.owner }}');
        self::assertStringContainsString('Its input, given by the workflows calling it', (string) $called->render());
        $called->call('activate');
        self::assertSame(303, $called->response()->getStatusCode());

        $this->id = self::getContainer()->get(WorkflowManager::class)->create('Caller', null, "trigger: { on: manual, object: person, label: Go }\nsteps: [{ key: no, type: refuse, message: no }]")->getId()->toRfc4122();
        $caller = $this->editor()
            ->call('addStep', ['at' => 'steps', 'type' => 'run_workflow'])
            ->set('model.steps.1.workflow', 'Welcome')
            ->call('addValue', ['at' => 'steps.1', 'list' => 'input'])
            ->set('model.steps.1.input.0.field', 'owner')
            ->set('model.steps.1.input.0.value', '{{ $trigger.record.full_name }}')
            ->call('removeStep', ['at' => 'steps.0']);
        $html = (string) $caller->render();
        // The workflows on called to choose from, and the inputs of the one chosen.
        self::assertStringContainsString('<option value="Welcome" selected', $html);
        self::assertStringContainsString('<option value="owner" selected', $html);
        $caller->call('activate');
        self::assertSame(303, $caller->response()->getStatusCode());
        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Caller');
        self::assertNotNull($workflow);
        self::assertStringContainsString("input:\n      owner: '{{ \$trigger.record.full_name }}'", (string) self::getContainer()->get(WorkflowManager::class)->activeVersion($workflow)?->getSource());
    }

    public function testShowsTheProblemsOfTheDraftByStep(): void
    {
        self::signInAsSuperAdmin($this->client);
        // What it names, once its structure holds.
        $html = (string) $this->editor()->set('model.steps.0.object', 'dragon')->call('activate')->render();
        self::assertStringContainsString('steps.0.object: There is no object &quot;dragon&quot;.', $html);

        // Its structure: a new if's branches with no step yet, shown under that branch.
        $html = (string) $this->editor()->call('addStep', ['at' => 'steps', 'type' => 'if'])->call('activate')->render();
        self::assertStringContainsString('steps.1.branches.0.steps: Required: a list of steps, one at least.', $html);
        self::assertNull(self::getContainer()->get(WorkflowManager::class)->activeVersion(self::getContainer()->get(WorkflowRepository::class)->findByName('Welcome') ?? throw new \LogicException()));
    }

    public function testTestsTheDraftOnARecord(): void
    {
        self::signInAsSuperAdmin($this->client);
        $ada = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('person', ['full_name' => 'Ada']));

        $html = (string) $this->editor()->set('testRecord', $ada->id)->call('runTest')->render();

        self::assertStringContainsString('Rolled back: nothing was kept, no request was sent.', $html);
        self::assertStringContainsString('Pet of Ada', $html);
    }

    public function testDuplicatesAStepWithFreeKeysInsideItToo(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()
            ->call('addStep', ['at' => 'steps', 'type' => 'iterator'])
            ->call('addStep', ['at' => 'steps.1.steps', 'type' => 'filter'])
            ->call('duplicateStep', ['at' => 'steps.1']);

        // The copy right after it, its key and its inner step's free again.
        $html = (string) $editor->render();
        self::assertStringContainsString('data-model="model.steps.1.key" value="iterator_1"', $html);
        self::assertStringContainsString('data-model="model.steps.1.steps.0.key" value="filter_1"', $html);
        self::assertStringContainsString('data-model="model.steps.2.key" value="iterator_2"', $html);
        self::assertStringContainsString('data-model="model.steps.2.steps.0.key" value="filter_2"', $html);
        self::assertStringContainsString('5 steps', $html);
    }

    public function testFoldsAStepToItsHead(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()->call('toggleStep', ['key' => 'pet']);
        self::assertStringNotContainsString('data-model="model.steps.0.key"', (string) $editor->render());

        $editor->call('toggleStep', ['key' => 'pet']);
        self::assertStringContainsString('data-model="model.steps.0.key" value="pet"', (string) $editor->render());
    }

    public function testAStepsPickerOffersTheOutputsOfTheStepsBeforeItOnly(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()->call('addStep', ['at' => 'steps', 'type' => 'filter']);

        // pet.id in the picker of the step after pet only: pet's own has no tab of earlier steps.
        $html = (string) $editor->call('pickTab', ['tab' => 'steps'])->render();
        self::assertSame(1, substr_count($html, 'data-variable-picker-path-param="pet.id"'));
        self::assertStringNotContainsString('data-variable-picker-path-param="filter_1.passed"', $html);

        // The record's fields on a tab of their own, its id with the event.
        $html = (string) $editor->call('pickTab', ['tab' => 'record'])->render();
        self::assertStringContainsString('data-variable-picker-path-param="$trigger.record.full_name"', $html);
        self::assertStringNotContainsString('data-variable-picker-path-param="$trigger.record.id"', $html);
        $html = (string) $editor->call('pickTab', ['tab' => 'trigger'])->render();
        self::assertStringContainsString('data-variable-picker-path-param="$trigger.record.id"', $html);
    }

    public function testTheRecordsFieldsAreOfferedWhileAStepIsIncomplete(): void
    {
        self::signInAsSuperAdmin($this->client);
        $editor = $this->editor()->call('pickTab', ['tab' => 'record']);

        // Just added, its title and its recipient not written yet.
        $html = (string) $editor->call('addStep', ['at' => 'steps', 'type' => 'notify'])->render();
        self::assertSame(2, substr_count($html, 'data-variable-picker-path-param="$trigger.record.full_name"'));
        $html = (string) $editor->call('pickTab', ['tab' => 'steps'])->render();
        self::assertStringContainsString('data-variable-picker-path-param="pet.id"', $html);

        // A button without its text yet.
        $html = (string) $editor->call('pickTab', ['tab' => 'record'])->set('model.trigger.on', 'manual')->set('model.trigger.label', '')->render();
        self::assertStringContainsString('data-variable-picker-path-param="$trigger.record.full_name"', $html);
    }

    public function testThePaletteGroupsTheStepTypes(): void
    {
        self::signInAsSuperAdmin($this->client);
        /** @var WorkflowEditor $component */
        $component = $this->editor()->component();
        $palette = $component->getPalette();

        self::assertSame(['logic', 'record', 'communication', 'flow'], array_keys($palette));
        self::assertSame(['send_email', 'notify', 'send_message', 'http_request'], $palette['communication']);
        // Every step type of a workspace offered, once.
        self::assertCount(\count($component->getStepTypes()), array_merge(...array_values($palette)));
    }

    public function testOnlyWhoHoldsAdminWorkflowsUsesIt(): void
    {
        self::signIn($this->client, 'anna@example.com', ['admin.metadata']);

        $this->expectException(AccessDeniedException::class);
        $this->editor()->render();
    }

    /**
     * @return array<mixed>
     */
    private function trigger(TestLiveComponent $editor): array
    {
        $props = json_decode((string) $editor->render()->crawler()->filter('.md-workflow-editor')->attr('data-live-props-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertIsArray($props['model'] ?? null);
        self::assertIsArray($props['model']['trigger'] ?? null);

        return $props['model']['trigger'];
    }

    private function editor(): TestLiveComponent
    {
        return $this->createLiveComponent('WorkflowEditor', ['workflowId' => $this->id], $this->client);
    }
}
