<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Rule;

use App\Module\Rule\Application\RuleDescriber;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Unit\Module\Rule\RuleSchemas;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RuleDescriberTest extends KernelTestCase
{
    public function testReadsARuleAsASentenceInTheUsersLanguage(): void
    {
        $container = self::getContainer();
        $describer = new RuleDescriber($container->get(TranslatorInterface::class));
        $rule = RuleJson::decode(['any' => [
            ['field' => 'status', 'op' => 'in', 'value' => ['open', 'review']],
            ['all' => [
                ['field' => 'amount', 'op' => 'between', 'value' => [10, 20]],
                ['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']],
                ['field' => 'urgent', 'op' => 'eq', 'value' => true],
            ]],
            ['field' => 'title', 'op' => 'empty'],
        ]]);

        self::assertSame(
            'Status is one of Open, In review or (Amount is between 10 and 20 and Owner is Current user and Urgent is yes) or Title is empty',
            $describer->describe($rule, RuleSchemas::tickets()),
        );
        $container->get(LocaleSwitcher::class)->runWithLocale('it', function () use ($describer, $rule): void {
            self::assertSame(
                'Status è uno tra Open, In review o (Amount è tra 10 e 20 e Owner è Current user e Urgent è sì) o Title è vuoto',
                $describer->describe($rule, RuleSchemas::tickets()),
            );
        });
        self::assertSame('Always', $describer->describe(RuleJson::decode(['all' => []]), RuleSchemas::tickets()));
        self::assertSame('Title contains "printer"', $describer->describe(RuleJson::decode(['field' => 'title', 'op' => 'contains', 'value' => 'printer']), RuleSchemas::tickets()));
    }
}
