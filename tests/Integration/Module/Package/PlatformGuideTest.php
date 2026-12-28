<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Block\Application\BlockTargets;
use App\Module\Block\Application\BlockYaml;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Model\BlockType;
use App\Module\Dashboard\Application\DashboardYaml;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\GridRendererCatalogInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\UI\Mcp\PlatformGuide;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\Definition\Condition;
use App\Module\Workflow\Application\Definition\DefinitionParser;
use App\Module\Workflow\Application\Definition\FormInput;
use App\Module\Workflow\Application\Definition\StepType;
use App\Module\Workflow\Application\Definition\TriggerEvent;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * What describe_platform says of views, forms, dashboards and workflows, held to what the app takes: its
 * example installed and its workflows activated, its lists compared with the engine's.
 */
final class PlatformGuideTest extends KernelTestCase
{
    public function testTheExamplesViewsFormAndWorkflowsWork(): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('admin@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(RbacManagerInterface::class)->assign('admin@example.com', Permissions::SUPER_ADMIN_ROLE);
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('admin@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $drafts = $container->get(PackageDrafts::class);
        $report = $drafts->install($drafts->write('admin@example.com', 'acme/crm', PlatformGuide::EXAMPLE));
        self::assertSame(['Announce a won deal', 'Check a won deal'], $report->workflows);

        self::assertSame(['pipeline'], $report->dashboards);

        $registry = $container->get(MetadataRegistryInterface::class);
        $deal = $registry->getObject('deal');
        // Kept whole by the sanitizer.
        self::assertStringContainsString('<fieldset><legend>Forecast</legend>{amount} {close_date} {stage}</fieldset>', (string) $deal->view(ViewKind::Form, 'main')?->source);
        self::assertTrue($deal->view(ViewKind::Grid, 'main')?->isDefault);
        self::assertSame('Company and contacts', $registry->getForm('company_card')->label);

        // The activation checks the fields, the paths and the roles, which the install does not.
        $manager = $container->get(WorkflowManager::class);
        foreach ($container->get(WorkflowRepository::class)->all() as $workflow) {
            $manager->activate($workflow);
            self::assertNotNull($manager->activeVersion($workflow));
        }
    }

    public function testTheWorkflowGuideNamesWhatTheEngineTakes(): void
    {
        $guide = PlatformGuide::WORKFLOWS;
        foreach (TriggerEvent::cases() as $event) {
            $event->isPlatform()
                ? self::assertStringNotContainsString($event->value, $guide)
                : self::assertMatchesRegularExpression('/^- [a-z_, ]*\b'.$event->value.'\b[a-z_, ]*:|\. '.$event->value.': /m', $guide);
        }

        $steps = substr($guide, (int) strpos($guide, "\nsteps,"), (int) strpos($guide, "\nPaths,") - (int) strpos($guide, "\nsteps,"));
        $names = implode('|', array_column(StepType::cases(), 'value'));
        foreach (StepType::cases() as $type) {
            if ($type->isPlatform()) {
                self::assertStringNotContainsString($type->value, $guide);
                continue;
            }
            // From its name to the next step's, or the end of the line.
            $described = 1 === preg_match('/(?:^- |\. )'.$type->value.': (.*?)(?=\. (?:'.$names.'): |$)/m', $steps, $match) ? $match[1] : '';
            self::assertNotSame('', $described, $type->value.' is not described.');
            foreach ($type->options() as $option => $required) {
                if ($type->writes() && \in_array($option, ['act_as', 'emit_events'], true)) {
                    // Said once, for the five of them.
                    self::assertStringContainsString($option.'?', $steps);
                    continue;
                }
                // A wait's two are one or the other.
                $optional = !$required && StepType::Wait !== $type;
                self::assertMatchesRegularExpression('/\b'.$option.($optional ? '\?/' : '\b(?!\?)/'), $described, $type->value.' takes '.$option.'.');
            }
        }

        self::assertStringContainsString('op: '.implode(', ', \array_slice(Condition::OPERATORS, 0, 10)), $guide);
        foreach (Condition::OPERATORS as $operator) {
            self::assertMatchesRegularExpression('/\b'.$operator.'\b/', $guide);
        }
        self::assertStringContainsString('type: '.implode('|', FormInput::TYPES), $guide);
        self::assertStringContainsString('At most '.DefinitionParser::MAX_STEPS.' steps', $guide);
    }

    public function testTheDashboardGuideNamesWhatADashboardTakes(): void
    {
        $guide = PlatformGuide::DASHBOARDS;
        $words = [
            ...array_column(FilterType::cases(), 'value'),
            ...array_column(PeriodPreset::cases(), 'value'),
            ...array_keys(RecordGrouping::PERIODS),
            ...RecordFilter::OPERATORS,
        ];
        foreach ($words as $word) {
            self::assertMatchesRegularExpression('/\b'.$word.'\b/', $guide);
        }
        foreach (TileType::cases() as $type) {
            $described = 1 === preg_match('/^- [a-z, ]*\b'.$type->value.'\b[a-z, ]*: (.*)$/m', $guide, $match) ? $match[1] : '';
            foreach ($type->keys() as $key) {
                self::assertMatchesRegularExpression('/\b'.$key.'\b/', $described, $type->value.' takes '.$key.'.');
            }
        }
        self::assertStringContainsString('(1 to '.DashboardYaml::MAX_TILES.',', $guide);
        self::assertStringContainsString('(up to '.DashboardYaml::MAX_FILTERS.',', $guide);
    }

    public function testTheBlockGuideNamesWhatABlockTakes(): void
    {
        $guide = PlatformGuide::BLOCKS;
        foreach (BlockType::cases() as $type) {
            self::assertMatchesRegularExpression('/^- '.$type->value.': /m', $guide);
        }
        $menu = 1 === preg_match('/^- menu: (.*)$/m', $guide, $match) ? $match[1] : '';
        foreach ([...array_column(TargetKind::cases(), 'value'), ...array_keys(self::getContainer()->get(BlockTargets::class)->names(TargetKind::Page))] as $word) {
            self::assertMatchesRegularExpression('/\b'.$word.'\b/', $menu);
        }
        self::assertStringContainsString('(1 to '.BlockYaml::MAX_ITEMS.')', $guide);
        self::assertStringContainsString('('.BlockYaml::MAX_LABEL_LENGTH.' characters at most)', $guide);
        self::assertStringContainsString(BlockYaml::MAX_TEXT_LENGTH.' characters at most', $guide);
    }

    public function testTheViewGuideNamesEachRenderer(): void
    {
        foreach (self::getContainer()->get(GridRendererCatalogInterface::class)->names() as $renderer) {
            self::assertMatchesRegularExpression('/^- renderers: .*\b'.$renderer.' \(options/m', PlatformGuide::VIEWS);
        }
    }
}
