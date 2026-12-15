<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Workflow;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\Definition\DefinitionParser;
use App\Module\Workflow\Application\Engine\DataChain;
use App\Module\Workflow\Application\Engine\RunLog;
use App\Module\Workflow\Application\Engine\WorkflowEngine;
use App\Module\Workflow\Application\ManualRuns;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Model\Workflow;
use App\Tests\Support\RunErrors;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Workflows and restricted fields (phase 3 of docs/internal/field-permissions-plan.md): what
 * runs for a user reads and writes as the user (a manual run, the editor's test, search_records,
 * set_values, the write steps); a step acting as a role, as the role; whoever activated the
 * workflow must hold a restricted field's permissions to write it through anyone.
 *
 * Employees with a salary and a unique code restricted for reading, a bonus restricted for
 * writing. The clerk
 * holds ROLE_CLERK, every permission on employee; payroll holds ROLE_PAYROLL, which contains
 * ROLE_CLERK and the permissions of the three.
 */
final class FieldRestrictionWorkflowsTest extends KernelTestCase
{
    private RecordManagerInterface $records;

    private RecordOutput $ada;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'bonus', 'number', 'Bonus');
        $metadata->createField('employee', 'note', 'text', 'Note');
        $metadata->createField('employee', 'code', 'text', 'Code', unique: true);
        $metadata->createField('employee', 'stage', 'status', 'Stage', settings: [
            'states' => [['value' => 'trial', 'label' => 'Trial'], ['value' => 'hired', 'label' => 'Hired']],
            'transitions' => [['name' => 'hire', 'label' => 'Hire', 'from' => ['trial'], 'to' => 'hired', 'roles' => []]],
        ]);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
        $metadata->restrictField('employee', 'bonus', FieldRestriction::Write);
        $metadata->restrictField('employee', 'code', FieldRestriction::Read);
        $metadata->restrictField('employee', 'stage', FieldRestriction::Write);
        $container->get(PermissionSynchronizer::class)->syncAll();

        $rbac = $container->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_CLERK', AuthItemType::ROLE);
        $rbac->addItem('ROLE_PAYROLL', AuthItemType::ROLE);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $rbac->addChild('ROLE_CLERK', 'record.employee.'.$action);
        }
        $rbac->addChild('ROLE_PAYROLL', 'ROLE_CLERK');
        foreach ([['salary', FieldAction::Read], ['salary', FieldAction::Write], ['bonus', FieldAction::Write], ['code', FieldAction::Read], ['code', FieldAction::Write], ['stage', FieldAction::Write]] as [$field, $action]) {
            $rbac->addChild('ROLE_PAYROLL', Permissions::field('employee', $field, $action));
        }
        foreach (['clerk@example.com' => 'ROLE_CLERK', 'payroll@example.com' => 'ROLE_PAYROLL'] as $email => $role) {
            $container->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Ada', 'Lovelace');
            $rbac->assign($email, $role);
        }
        $this->records = $container->get(RecordManagerInterface::class);
        $this->ada = $this->records->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3000, 'bonus' => 100, 'code' => 'E1']));
    }

    public function testAManualRunReadsTheRecordAndSearchesAsWhoeverRunsIt(): void
    {
        $workflow = $this->manual('Colleagues', <<<'YAML'
            - { key: all, type: search_records, object: employee, where: [{ field: name, op: neq, value: Nobody }] }
            YAML);
        $paid = $this->manual('Well paid', <<<'YAML'
            - { key: paid, type: search_records, object: employee, where: [{ field: salary, op: gt, value: 2000 }] }
            YAML);

        $this->signIn('clerk@example.com');
        $run = $this->runManually($workflow);
        self::assertSame(RunLog::COMPLETED, $run->status, (string) RunErrors::english($run->error));
        self::assertSame(['id', 'name', 'bonus', 'note', 'stage', 'active', 'listed', 'visible'], array_keys($this->triggerRecord($run)));
        self::assertSame(['id', 'name', 'bonus', 'note', 'stage', 'active', 'listed', 'visible'], array_keys($this->found($run, 'all')));

        // A filter on it would tell the salary by elimination: the step fails, with its reason.
        $run = $this->runManually($paid);
        self::assertSame(RunLog::FAILED, $run->status);
        self::assertSame('Field "salary" of "employee" cannot be read.', RunErrors::english($run->error));

        $this->signIn('payroll@example.com');
        $run = $this->runManually($workflow);
        self::assertEquals(3000, $this->triggerRecord($run)['salary'] ?? null);
        self::assertEquals(3000, $this->found($run, 'all')['salary'] ?? null);
        self::assertSame(RunLog::COMPLETED, $this->runManually($paid)->status);
    }

    public function testTheEditorsTestRunsAsWhoeverTestsIt(): void
    {
        $definition = (new DefinitionParser())->parse(<<<'YAML'
            trigger: { on: updated, object: employee, when: after }
            steps:
              - { key: paid, type: search_records, object: employee, where: [{ field: salary, op: gt, value: 2000 }] }
            YAML);
        $engine = self::getContainer()->get(WorkflowEngine::class);

        $this->signIn('clerk@example.com');
        $run = $engine->dryRun($definition, 'Test', $this->ada->id);
        self::assertSame([RunLog::FAILED, 'Field "salary" of "employee" cannot be read.'], [$run->status, RunErrors::english($run->error)]);
        self::assertArrayNotHasKey('salary', $this->triggerRecord($run));

        $this->signIn('payroll@example.com');
        self::assertSame(RunLog::COMPLETED, $engine->dryRun($definition, 'Test', $this->ada->id)->status);
    }

    public function testSetValuesRefusesAFieldTheWriterMayNotChange(): void
    {
        $this->signIn('payroll@example.com');
        $this->activate('Bonus', <<<'YAML'
            trigger: { on: created, object: employee, when: before }
            steps:
              - { key: bonus, type: set_values, values: { bonus: 50 } }
            YAML);

        self::assertEquals(50, $this->records->create(new RecordInput('employee', ['name' => 'Bea']))->get('bonus'));

        $this->signIn('clerk@example.com');
        try {
            $this->records->create(new RecordInput('employee', ['name' => 'Carla']));
            self::fail('Refused.');
        } catch (RecordValidationFailed $e) {
            self::assertSame('The workflow "Bonus" could not run: bonus: You may not change this field.', RunErrors::english($e->errors[''][0] ?? null));
        }
        self::assertSame(['Ada', 'Bea'], $this->names());
    }

    public function testSetValuesNeedsItsActivatorToHoldTheFieldsPermission(): void
    {
        $this->signIn('clerk@example.com');
        $this->activate('Bonus', <<<'YAML'
            trigger: { on: created, object: employee, when: before }
            steps:
              - { key: bonus, type: set_values, values: { bonus: 50 } }
            YAML);

        // Payroll may write the bonus; the clerk, who wrote the workflow, may not through them.
        $this->signIn('payroll@example.com');
        try {
            $this->records->create(new RecordInput('employee', ['name' => 'Bea']));
            self::fail('Refused.');
        } catch (RecordValidationFailed $e) {
            self::assertSame('The workflow "Bonus" could not run: clerk@example.com, who activated it, no longer holds field.employee.bonus.write.', RunErrors::english($e->errors[''][0] ?? null));
        }
    }

    public function testAWriteStepWritesAFieldAsWhoeverTriggeredIt(): void
    {
        $this->signIn('payroll@example.com');
        $this->activate('Reward', <<<'YAML'
            trigger: { on: updated, object: employee, when: after, fields: [note] }
            steps:
              - { key: reward, type: update_record, object: employee, id: '{{ $trigger.record.id }}', values: { bonus: 200 } }
            YAML);

        $this->signIn('clerk@example.com');
        $this->records->update($this->ada->id, new RecordInput('employee', ['note' => 'Great']));
        self::assertEquals(100, $this->employee()->get('bonus'));
        self::assertSame(['failed', 'clerk@example.com does not hold field.employee.bonus.write.'], [$this->lastRun()['status'], RunErrors::english($this->lastRun()['error'])]);

        $this->signIn('payroll@example.com');
        $this->records->update($this->ada->id, new RecordInput('employee', ['note' => 'Greater']));
        self::assertSame('completed', $this->lastRun()['status'], (string) RunErrors::english($this->lastRun()['error']));
        self::assertEquals(200, $this->employee()->get('bonus'));
    }

    public function testAnUpsertMatchesOnAFieldWhoeverRunsItMayRead(): void
    {
        $workflow = $this->manual('Upsert', <<<'YAML'
            - { key: up, type: upsert_record, object: employee, match: code, values: { name: Dora, code: E2 } }
            YAML);

        $this->signIn('clerk@example.com');
        $run = $this->runManually($workflow);
        self::assertSame([RunLog::FAILED, 'Field "code" of "employee" cannot be read.'], [$run->status, RunErrors::english($run->error)]);

        $this->signIn('payroll@example.com');
        self::assertSame(RunLog::COMPLETED, $this->runManually($workflow)->status);
        $names = $this->names();
        sort($names);
        self::assertSame(['Ada', 'Dora'], $names);
    }

    public function testAStepActingAsARoleReadsAndWritesTheRolesFields(): void
    {
        // Payroll activates them, and may give both roles.
        $rewardAsPayroll = $this->manual('Reward as payroll', <<<'YAML'
            - { key: reward, type: update_record, object: employee, id: '{{ $trigger.record.id }}', values: { bonus: 300 }, act_as: ROLE_PAYROLL }
            YAML);
        $rewardAsClerk = $this->manual('Reward as clerk', <<<'YAML'
            - { key: reward, type: update_record, object: employee, id: '{{ $trigger.record.id }}', values: { bonus: 400 }, act_as: ROLE_CLERK }
            YAML);
        $paidAsClerk = $this->manual('Paid as clerk', <<<'YAML'
            - { key: paid, type: search_records, object: employee, where: [{ field: salary, op: gt, value: 2000 }], act_as: ROLE_CLERK }
            YAML);

        // The clerk may not write the bonus; the role the step acts as may.
        $this->signIn('clerk@example.com');
        $run = $this->runManually($rewardAsPayroll);
        self::assertSame(RunLog::COMPLETED, $run->status, (string) RunErrors::english($run->error));
        self::assertEquals(300, $this->employee()->get('bonus'));

        // Payroll may; the role the step acts as may not, whoever runs it.
        $this->signIn('payroll@example.com');
        $run = $this->runManually($rewardAsClerk);
        self::assertSame([RunLog::FAILED, 'bonus: You may not change this field.'], [$run->status, RunErrors::english($run->error)]);
        $run = $this->runManually($paidAsClerk);
        self::assertSame([RunLog::FAILED, 'Field "salary" of "employee" cannot be read.'], [$run->status, RunErrors::english($run->error)]);
        self::assertEquals(300, $this->employee()->get('bonus'));
    }

    public function testATransitionStepTakesAStatusAsWhoeverTriggeredItOrTheRole(): void
    {
        $hire = $this->manual('Hire', <<<'YAML'
            - { key: hire, type: transition, object: employee, id: '{{ $trigger.record.id }}', field: stage, name: hire }
            YAML);
        $hireAsClerk = $this->manual('Hire as clerk', <<<'YAML'
            - { key: hire, type: transition, object: employee, id: '{{ $trigger.record.id }}', field: stage, name: hire, act_as: ROLE_CLERK }
            YAML);

        $this->signIn('clerk@example.com');
        $run = $this->runManually($hire);
        self::assertSame([RunLog::FAILED, 'clerk@example.com does not hold field.employee.stage.write.'], [$run->status, RunErrors::english($run->error)]);

        // Payroll may; the role the step acts as may not, whoever runs it.
        $this->signIn('payroll@example.com');
        $run = $this->runManually($hireAsClerk);
        self::assertSame([RunLog::FAILED, 'stage: You may not change this field.'], [$run->status, RunErrors::english($run->error)]);
        self::assertSame('trial', $this->employee()->get('stage'));

        $this->signIn('payroll@example.com');
        $run = $this->runManually($hire);
        self::assertSame(RunLog::COMPLETED, $run->status, (string) RunErrors::english($run->error));
        self::assertSame('hired', $this->employee()->get('stage'));
    }

    private function signIn(string $email): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function activate(string $name, string $yaml): Workflow
    {
        $manager = self::getContainer()->get(WorkflowManager::class);
        $workflow = $manager->create($name, null, $yaml);
        $manager->activate($workflow);

        return $workflow;
    }

    /**
     * A manual workflow on employees, activated by payroll, which both users may run.
     */
    private function manual(string $name, string $steps): Workflow
    {
        $this->signIn('payroll@example.com');
        $workflow = $this->activate($name, "trigger: { on: manual, object: employee, label: Go }\nsteps:\n".$steps);
        foreach (['clerk@example.com', 'payroll@example.com'] as $email) {
            self::getContainer()->get(RbacManagerInterface::class)->assign($email, Permissions::workflowRun($workflow->getId()->toRfc4122()));
        }

        return $workflow;
    }

    private function runManually(Workflow $workflow): RunLog
    {
        $runs = self::getContainer()->get(ManualRuns::class);

        return $runs->run($runs->get($workflow->getId()->toRfc4122()), $this->ada->id, []);
    }

    /**
     * @return array<mixed>
     */
    private function triggerRecord(RunLog $run): array
    {
        $record = (new DataChain($run->chain))->get('$trigger.record');
        self::assertIsArray($record);

        return $record;
    }

    /**
     * @return array<mixed> Ada, as the search step found her
     */
    private function found(RunLog $run, string $step): array
    {
        $first = (new DataChain($run->chain))->get($step.'.first');
        self::assertIsArray($first);

        return $first;
    }

    /**
     * Ada as stored: read with no one signed in.
     */
    private function employee(): RecordOutput
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);

        return self::getContainer()->get(RecordFinderInterface::class)->find('employee', $this->ada->id) ?? self::fail('No Ada.');
    }

    /**
     * @return list<mixed>
     */
    private function names(): array
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);

        return array_map(static fn (RecordOutput $record): mixed => $record->get('name'), iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each('employee'), false));
    }

    /**
     * @return array<string, mixed>
     */
    private function lastRun(): array
    {
        $run = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM core.workflow_run ORDER BY started_at DESC LIMIT 1');
        self::assertIsArray($run);

        return $run;
    }
}
