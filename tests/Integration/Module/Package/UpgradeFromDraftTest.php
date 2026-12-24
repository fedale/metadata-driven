<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Application\Upgrade\UpgradeReport;
use App\Module\Package\Domain\Draft\PackageDraft;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Contract\PackagedWorkflowsInterface;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Tests\Support\ExamplePackage;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A package upgraded to a draft: each conflict chosen, and nothing done to the workspace's
 * records, roles and workflows that whoever upgrades could not do there by hand.
 */
final class UpgradeFromDraftTest extends KernelTestCase
{
    private const string OWNER = 'admin@example.com';

    private const array FILES = [
        'package.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Package
            id: acme/tools
            spec: { version: 1.0.0, label: Tools, license: proprietary, requires: { format: metadata-driven/v2 }, resources: ['objects/*.yaml', 'views/*.yaml', 'forms/*.yaml', 'seeds/*.yaml', 'roles/*.yaml', 'workflows/*.yaml'] }
            YAML,
        'objects/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.tool
            spec:
              name: tool
              label: Tool
              plural: Tools
              fields:
                - { id: acme.tool.code, name: code, type: text, label: Code, required: true, unique: true }
                - { id: acme.tool.brand, name: brand, type: text, label: Brand }
            YAML,
        'views/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: View
            id: acme.tool.grid.main
            spec: { object: acme.tool, kind: grid, name: main, default: true, source: "columns:\n  - code\n" }
            YAML,
        'forms/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Form
            id: acme.tool_card
            spec: { name: tool_card, definition: { label: Tool card, object: acme.tool, fields: [code] } }
            YAML,
        'seeds/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Seed
            id: acme.seed.tool
            spec:
              object: acme.tool
              key: code
              mode: managed
              records:
                - { code: HAM }
                - { code: SAW }
            YAML,
        'roles/keeper.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Role
            id: acme.role.keeper
            spec:
              name: ROLE_KEEPER
              label: Keeper
              records:
                - { object: acme.tool, actions: [read] }
            YAML,
        'workflows/check.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Workflow
            id: acme.workflow.check
            spec:
              name: Check a tool
              definition:
                trigger: { on: deleted, object: acme.tool, when: before }
                steps: [{ key: no, type: refuse, message: Tools stay. }]
            YAML,
    ];

    protected function setUp(): void
    {
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $drafts->install($drafts->write(self::OWNER, 'acme/tools', self::FILES));
        self::getContainer()->get(UserManagerInterface::class)->createUser(self::OWNER, 'correct horse battery staple', 'Ada', 'Lovelace');
        $this->allow(Permissions::ADMINISTER, 'record.tool.read');
    }

    public function testEachConflictIsChosen(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->relabelObject('tool', 'Utensil', 'Utensils');
        $metadata->relabelField('tool', 'brand', 'Maker');
        $draft = $this->newVersion('1.0.1', ['objects/tool.yaml' => ['label: Tool' => 'label: Implement', 'label: Brand' => 'label: Make']]);

        $e = $this->refused($draft, ['field:acme.tool.brand' => Strategy::Overwrite]);
        self::assertTrue($e->conflicts);
        self::assertSame(['"object:acme.tool" (objects/tool.yaml: change object acme.tool).'], $e->reasons);
        self::assertStringContainsString('"field:acme.tool.code" is no conflict', implode(' ', $this->refused($draft, ['field:acme.tool.code' => Strategy::Keep])->reasons));
        self::assertSame(['Utensil', 'Maker', '1.0.0'], $this->labels());

        $report = $this->upgrade($draft, ['object:acme.tool' => Strategy::Keep, 'field:acme.tool.brand' => Strategy::Overwrite]);
        self::assertSame([['objects/tool.yaml: change field acme.tool.brand'], ['objects/tool.yaml: change object acme.tool']], [array_map(strval(...), $report->applied), array_map(strval(...), $report->kept)]);
        self::assertSame(['Utensil', 'Make', '1.0.1'], $this->labels());
    }

    public function testRecordsAreWrittenByWhoMayWriteThem(): void
    {
        $draft = $this->newVersion('1.0.1', ['seeds/tool.yaml' => ['- { code: HAM }' => '- { code: HAM, brand: Bosch }', '- { code: SAW }' => '- { code: AXE }']]);

        $reasons = [
            'It would update records of "tool" (seeds/tool.yaml), which you may not do, or not to all of them.',
            'It would create records of "tool" (seeds/tool.yaml), which you may not do, or not to all of them.',
            'It would delete records of "tool" (seeds), which you may not do, or not to all of them.',
        ];
        self::assertSame($reasons, self::getContainer()->get(PackageDrafts::class)->previewUpgrade($draft)->refusals);
        self::assertSame($reasons, $this->refused($draft)->reasons);
        $this->allow('record.tool.update', 'record.tool.create', 'record.tool.delete');
        $this->upgrade($draft);

        $codes = [];
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('tool') as $record) {
            $codes[] = [$record->values['code'], $record->values['brand']];
        }
        self::assertEqualsCanonicalizing([['HAM', 'Bosch'], ['AXE', null]], $codes);
    }

    /**
     * Deleting by hand asks for the right on what the delete cascades to: so does an upgrade,
     * through any number of relations, by the rule the new version gives them.
     */
    public function testRecordsDeletedByCascadeAreDeletedByWhoMayDeleteThem(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('loan', 'Loan', 'Loans');
        $metadata->createField('loan', 'tool', 'relation', 'Tool', settings: ['target' => 'tool', 'onDelete' => 'cascade']);
        $metadata->createObject('fine', 'Fine', 'Fines');
        $metadata->createField('fine', 'loan', 'relation', 'Loan', settings: ['target' => 'loan', 'onDelete' => 'cascade']);
        $this->allow('record.tool.delete');
        $records = self::getContainer()->get(RecordManagerInterface::class);
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('tool') as $record) {
            $loan = $records->create(new RecordInput('loan', ['tool' => $record->id]));
            $records->create(new RecordInput('fine', ['loan' => $loan->id]));
        }
        $draft = $this->newVersion('1.0.1', ['seeds/tool.yaml' => ['    - { code: SAW }' => '']]);

        $refusal = static fn (string $object): string => \sprintf('It would delete records of "%s" (seeds), which you may not do, or not to all of them.', $object);
        self::assertSame([$refusal('loan'), $refusal('fine')], self::getContainer()->get(PackageDrafts::class)->previewUpgrade($draft)->refusals);
        self::assertSame([$refusal('loan'), $refusal('fine')], $this->refused($draft)->reasons);
        self::assertSame([2, 2, 2], [$this->recordCount('tool'), $this->recordCount('loan'), $this->recordCount('fine')]);

        $this->allow('record.loan.delete', 'record.fine.delete');
        $this->upgrade($draft);
        self::assertSame([1, 1, 1], [$this->recordCount('tool'), $this->recordCount('loan'), $this->recordCount('fine')]);
    }

    /**
     * A relation this version adds, filled by a migration step, or whose rule it changes.
     */
    public function testACascadeOfTheNewVersionCounts(): void
    {
        $crate = <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.crate
            spec:
              name: crate
              label: Crate
              plural: Crates
              fields:
                - { id: acme.crate.tool, name: tool, type: relation, label: Tool, settings: { target: acme.tool } }
            YAML;
        $this->upgrade($this->newVersion('1.1.0', [], ['objects/crate.yaml' => $crate]));
        $this->allow('record.tool.delete', 'record.crate.read', 'record.crate.update');
        $seeds = ['    - { code: SAW }' => ''];
        $refusal = 'It would delete records of "crate" (seeds), which you may not do, or not to all of them.';

        $changed = $this->newVersion('2.0.0', ['seeds/tool.yaml' => $seeds], ['objects/crate.yaml' => str_replace('target: acme.tool', 'target: acme.tool, onDelete: cascade', $crate)]);
        self::assertSame([$refusal], $this->refused($changed)->reasons);

        $added = $this->newVersion('2.0.0', [
            'package.yaml' => ['version: 1.0.0' => "version: 2.0.0, migrations: { '2.0.0': [{ op: copy_values, from: acme.crate.tool, to: acme.crate.held }] }"],
            'seeds/tool.yaml' => $seeds,
        ], ['objects/crate.yaml' => $crate."\n    - { id: acme.crate.held, name: held, type: relation, label: Held, settings: { target: acme.tool, onDelete: cascade } }"]);
        self::assertSame([$refusal], $this->refused($added)->reasons);
    }

    /**
     * Copied from a field this version adds, empty, it would clear one the workspace filled.
     */
    public function testAStepFromANewFieldWritesTheRecordsToo(): void
    {
        $this->allow('record.tool.update');
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('tool') as $record) {
            self::getContainer()->get(RecordManagerInterface::class)->update($record->id, new RecordInput('tool', ['brand' => 'Mine']));
        }
        self::getContainer()->get(RbacManagerInterface::class)->revoke(self::OWNER, 'record.tool.update');
        $this->allow();
        $draft = $this->newVersion('2.0.0', [
            'package.yaml' => ['version: 1.0.0' => "version: 2.0.0, migrations: { '2.0.0': [{ op: copy_values, from: acme.tool.maker, to: acme.tool.brand }] }"],
            'objects/tool.yaml' => ['    - { id: acme.tool.brand' => "    - { id: acme.tool.maker, name: maker, type: text, label: Maker }\n    - { id: acme.tool.brand"],
        ]);

        self::assertSame(['It would update records of "tool" (spec.migrations), which you may not do, or not to all of them.'], $this->refused($draft)->reasons);
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('tool') as $record) {
            self::assertSame('Mine', $record->values['brand']);
        }
    }

    /**
     * The record module refuses it, as any write of theirs: a seed's row and a migration step.
     */
    public function testAFieldRestrictedForWritingIsNotWritten(): void
    {
        $this->allow('record.tool.update');
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('tool', 'brand', FieldRestriction::Write);
        $seeded = $this->newVersion('1.0.1', ['seeds/tool.yaml' => ['- { code: HAM }' => '- { code: HAM, brand: Bosch }']]);
        self::assertStringContainsString('brand: You may not change this field.', implode(' ', $this->refused($seeded)->reasons));

        $copied = $this->newVersion('2.0.0', ['package.yaml' => ['version: 1.0.0' => "version: 2.0.0, migrations: { '2.0.0': [{ op: copy_values, from: acme.tool.code, to: acme.tool.brand }] }"]]);
        self::assertStringContainsString('You may not change this field.', implode(' ', $this->refused($copied)->reasons));

        $this->allow('field.tool.brand.write');
        $this->upgrade($this->newVersion('1.0.1', ['seeds/tool.yaml' => ['- { code: HAM }' => '- { code: HAM, brand: Bosch }']]));
    }

    /**
     * The role may be given to whoever upgrades: a draft is no way around the roles page.
     */
    public function testARoleGainsNothingWhoUpgradesDoesNotHold(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('salary', 'Salary', 'Salaries');
        $draft = $this->newVersion('1.1.0', ['roles/keeper.yaml' => ['[read]' => '[read, delete]']]);

        self::assertStringContainsString('"ROLE_KEEPER", which needs the permission to manage them (admin.roles)', implode(' ', $this->refused($draft)->reasons));
        $this->allow(Permissions::ROLES);
        self::assertSame(['It would give "record.tool.delete" to the role "ROLE_KEEPER": you do not hold it, or hold it only on some records.'], $this->refused($draft)->reasons);

        // Nor through a role this version adds.
        $through = $this->newVersion('1.1.0', ['roles/keeper.yaml' => ['label: Keeper' => "label: Keeper\n  includes: [acme.role.remover]"]], [
            'roles/remover.yaml' => str_replace(['acme.role.keeper', 'ROLE_KEEPER', '[read]'], ['acme.role.remover', 'ROLE_REMOVER', '[delete]'], self::FILES['roles/keeper.yaml']),
        ]);
        self::assertSame(['It would give "record.tool.delete" to the role "ROLE_KEEPER": you do not hold it, or hold it only on some records.'], $this->refused($through)->reasons);

        $this->allow('record.tool.delete');
        $this->upgrade($through);
        self::assertSame(['ROLE_REMOVER'], self::getContainer()->get(WorkspaceRolesInterface::class)->childRolesOf('ROLE_KEEPER'));
    }

    public function testARoleHeldByWhoHasMoreIsNotChanged(): void
    {
        self::getContainer()->get(RbacManagerInterface::class)->assign('boss@example.com', 'ROLE_KEEPER');
        self::getContainer()->get(RbacManagerInterface::class)->assign('boss@example.com', Permissions::SETTINGS);
        $this->allow(Permissions::ROLES);

        self::assertStringContainsString('You may not change the role "ROLE_KEEPER"', implode(' ', $this->refused($this->newVersion('1.0.1', ['roles/keeper.yaml' => ['label: Keeper' => 'label: Guard']]))->reasons));
    }

    public function testARoleTakesWhatThisVersionAdds(): void
    {
        $this->allow(Permissions::ROLES);
        $this->upgrade($this->newVersion('1.1.0', ['roles/keeper.yaml' => ['[read] }' => "[read] }\n    - { object: acme.crate, actions: [read, create] }"]], [
            'objects/crate.yaml' => <<<'YAML'
                format: metadata-driven/v2
                kind: Object
                id: acme.crate
                spec: { name: crate, label: Crate, plural: Crates, fields: [{ id: acme.crate.code, name: code, type: text, label: Code }] }
                YAML,
        ]));

        self::assertContains('record.crate.create', self::getContainer()->get(WorkspaceRolesInterface::class)->permissionsOf('ROLE_KEEPER'));
    }

    public function testAWorkflowIsStoppedByWhoManagesThem(): void
    {
        $draft = $this->newVersion('2.0.0', [], ['workflows/check.yaml' => null]);

        self::assertStringContainsString('stop the workflow "acme.workflow.check"', implode(' ', $this->refused($draft)->reasons));
        $this->allow(Permissions::WORKFLOWS);
        self::assertSame(['workflows/check.yaml: remove workflow acme.workflow.check'], array_map(strval(...), $this->upgrade($draft)->applied));
        // Left to the workspace.
        self::assertCount(1, self::getContainer()->get(PackagedWorkflowsInterface::class)->all());
    }

    /**
     * The workflow finding a tool by its brand keeps it unique, unless the version stops it too.
     */
    public function testAFieldAWorkflowMatchesOnIsFreedWithTheWorkflow(): void
    {
        $this->allow(Permissions::WORKFLOWS, 'record.tool.create', 'record.tool.update', 'record.tool.delete');
        $unique = ['objects/tool.yaml' => ['name: brand, type: text, label: Brand' => 'name: brand, type: text, label: Brand, unique: true']];
        $matching = ['workflows/match.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Workflow
            id: acme.workflow.match
            spec:
              name: Match a tool
              definition:
                trigger: { on: deleted, object: acme.tool, when: after }
                steps: [{ key: up, type: upsert_record, object: acme.tool, match: brand, values: { brand: Bosch, code: BSH } }]
            YAML];
        $this->upgrade($this->newVersion('1.1.0', $unique, $matching));
        $workflows = self::getContainer()->get(WorkflowRepository::class);
        foreach ($workflows->all() as $workflow) {
            if ('Match a tool' === $workflow->getName()) {
                self::getContainer()->get(WorkflowManager::class)->activate($workflow);
            }
        }

        self::assertStringContainsString('Field "tool.brand" must stay unique, one record is found by it: workflow "Match a tool"', implode(' ', $this->refused($this->newVersion('1.2.0', [], $matching))->reasons));
        $this->upgrade($this->newVersion('2.0.0', [], ['workflows/match.yaml' => null]));
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('tool')->field('brand')->isUnique);
    }

    /**
     * Its draft may be one someone is writing. A workflow this version adds is nobody's yet.
     */
    public function testAWorkflowIsChangedByWhoManagesThem(): void
    {
        $changed = $this->newVersion('1.1.0', ['workflows/check.yaml' => ['Tools stay.' => 'They go.']]);
        self::assertSame(['It would change the workflow "acme.workflow.check", which needs the permission to manage them (admin.workflows).'], $this->refused($changed)->reasons);

        $this->upgrade($this->newVersion('1.1.0', [], [
            'workflows/other.yaml' => str_replace(['acme.workflow.check', 'Check a tool'], ['acme.workflow.other', 'Check it again'], self::FILES['workflows/check.yaml']),
        ]));
        self::assertCount(2, self::getContainer()->get(PackagedWorkflowsInterface::class)->all());

        $this->allow(Permissions::WORKFLOWS);
        $this->upgrade($this->newVersion('1.2.0', ['workflows/check.yaml' => ['Tools stay.' => 'They go.']]));
    }

    public function testWhatWasRemovedHereComesBackOrIsRefusedInWords(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->deleteView('tool', ViewKind::Grid, 'main');
        $metadata->deleteForm('tool_card');
        $metadata->archiveField('tool', 'brand');
        $draft = $this->newVersion('1.0.1', [
            'views/tool.yaml' => ['- code' => '- { field: code, label: Id }'],
            'forms/tool.yaml' => ['label: Tool card' => 'label: Card'],
            'objects/tool.yaml' => ['label: Brand' => 'label: Make'],
        ]);
        $choices = ['view:acme.tool.grid.main' => Strategy::Overwrite, 'form:acme.tool_card' => Strategy::Overwrite];

        self::assertStringContainsString('it, or its object, was archived here', implode(' ', $this->refused($draft, $choices + ['field:acme.tool.brand' => Strategy::Overwrite])->reasons));
        $this->upgrade($draft, $choices + ['field:acme.tool.brand' => Strategy::Keep]);

        $registry = self::getContainer()->get(MetadataRegistryInterface::class);
        self::assertTrue($registry->hasForm('tool_card'));
        self::assertNotNull($registry->getObject('tool')->view(ViewKind::Grid));
        self::assertFalse($registry->getObject('tool')->hasField('brand'));
    }

    public function testAnObjectArchivedHereTakesNoNewField(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->deleteForm('tool_card');
        self::getContainer()->get(MetadataManagerInterface::class)->archiveObject('tool');

        $e = $this->refused($this->newVersion('1.1.0', ['objects/tool.yaml' => ['    - { id: acme.tool.brand' => "    - { id: acme.tool.size, name: size, type: text, label: Size }\n    - { id: acme.tool.brand"]]));
        self::assertStringContainsString('field acme.tool.size: it, or its object, was archived here', implode(' ', $e->reasons));
    }

    public function testARecordNoOneMayReadStopsAChosenOverwriteToo(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('loan', 'Loan', 'Loans');
        $metadata->createField('loan', 'tool', 'relation', 'Tool', settings: ['target' => 'tool', 'onDelete' => 'restrict']);
        $this->allow('record.tool.update', 'record.tool.create', 'record.tool.delete');
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('tool') as $record) {
            $records->update($record->id, new RecordInput('tool', ['brand' => 'Mine']));
        }
        $draft = $this->newVersion('1.0.1', ['seeds/tool.yaml' => ['    - { code: SAW }' => '']]);

        self::assertStringContainsString('looks at the records of "loan"', implode(' ', $this->refused($draft, ['record:seeds/tool.yaml:SAW' => Strategy::Overwrite])->reasons));
        // Kept, it deletes nothing, and looks at no loan.
        $this->upgrade($draft, ['record:seeds/tool.yaml:SAW' => Strategy::Keep]);
    }

    public function testOnlyAPackageOfADraft(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::places(), ExamplePackage::PLACES);
        $draft = self::getContainer()->get(PackageDrafts::class)->write(self::OWNER, 'acme/places', ['package.yaml' => str_replace(['acme/tools', '1.0.0'], ['acme/places', '9.0.0'], self::FILES['package.yaml'])]);

        self::assertStringContainsString('was not installed from a draft', implode(' ', $this->refused($draft)->reasons));
    }

    /**
     * @param array<string, array<string, string>> $changes path => old text => new text
     * @param array<string, string|null>           $files   added, or removed with null
     */
    private function newVersion(string $version, array $changes, array $files = []): PackageDraft
    {
        $written = ['package.yaml' => str_replace('version: 1.0.0', 'version: '.$version, self::FILES['package.yaml'])];
        foreach ($changes as $path => $texts) {
            $content = self::FILES[$path] ?? '';
            foreach ($texts as $old => $new) {
                self::assertStringContainsString($old, $content);
                $content = str_replace($old, $new, $content);
            }
            $written[$path] = $content;
        }

        return self::getContainer()->get(PackageDrafts::class)->write(self::OWNER, 'acme/tools', $written + $files + self::FILES);
    }

    /**
     * @param array<string, Strategy> $choices
     */
    private function upgrade(PackageDraft $draft, array $choices = []): UpgradeReport
    {
        return self::getContainer()->get(PackageDrafts::class)->upgrade($draft, $choices);
    }

    /**
     * @param array<string, Strategy> $choices
     */
    private function refused(PackageDraft $draft, array $choices = []): UpgradeRefused
    {
        try {
            $this->upgrade($draft, $choices);
        } catch (UpgradeRefused $e) {
            return $e;
        }
        self::fail('It must be refused.');
    }

    /**
     * @return array{string, string, string|null} the object's label, its brand's, the version installed
     */
    private function labels(): array
    {
        $tool = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('tool');

        return [$tool->labelSingular, $tool->field('brand')->label, self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/tools')?->getVersion()];
    }

    private function recordCount(string $object): int
    {
        return iterator_count(self::getContainer()->get(RecordFinderInterface::class)->each($object));
    }

    private function allow(string ...$permissions): void
    {
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($permissions as $permission) {
            $container->get(RbacManagerInterface::class)->assign(self::OWNER, $permission);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier(self::OWNER);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
