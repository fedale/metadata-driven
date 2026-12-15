<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Application\RuleVariables;
use App\Module\Rule\Application\Variable\ClockVariables;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class RuleVariablesTest extends TestCase
{
    public function testGathersTheVariablesOfEveryProviderAndAsksTheOneGivingIt(): void
    {
        $variables = new RuleVariables([new ClockVariables(new MockClock('2026-12-15 10:00:00', 'Europe/Rome')), self::user(static fn (): string => 'lena@example.com')]);

        self::assertSame(['NOW', 'TODAY', 'CURRENT_USER.email'], array_map(static fn (VariableDefinition $definition): string => $definition->name, $variables->definitions()));
        $values = $variables->values();
        self::assertSame('2026-12-15', $values->get('TODAY'));
        self::assertSame('lena@example.com', $values->get('CURRENT_USER.email'));
        self::assertNull($values->get('CURRENT_TEAM'));
    }

    /**
     * Read anew on each run: a worker reuses the service for the next request's user.
     */
    public function testValuesAreReadForEachRun(): void
    {
        $email = 'lena@example.com';
        $variables = new RuleVariables([self::user(static function () use (&$email): string {
            return $email;
        })]);

        self::assertSame('lena@example.com', $variables->values()->get('CURRENT_USER.email'));
        $email = 'bruno@example.com';
        self::assertSame('bruno@example.com', $variables->values()->get('CURRENT_USER.email'));
    }

    public function testAVariableGivenTwiceIsAMistake(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The variable "CURRENT_USER.email" is given by both');

        (new RuleVariables([self::user(static fn (): string => 'a@example.com'), self::user(static fn (): string => 'b@example.com')]))->definitions();
    }

    public function testRefusesANameThatIsNoVariable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new VariableDefinition('current_user', 'Current user', ValueType::Id);
    }

    /**
     * @param \Closure(): string $email the email of the user signed in now
     */
    private static function user(\Closure $email): VariableProviderInterface
    {
        return new class($email) implements VariableProviderInterface {
            /**
             * @param \Closure(): string $email
             */
            public function __construct(private readonly \Closure $email)
            {
            }

            public function variables(): array
            {
                return [new VariableDefinition('CURRENT_USER.email', 'Email', ValueType::Text)];
            }

            public function value(string $name): mixed
            {
                return ($this->email)();
            }
        };
    }
}
