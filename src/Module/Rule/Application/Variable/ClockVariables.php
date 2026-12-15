<?php

declare(strict_types=1);

namespace App\Module\Rule\Application\Variable;

use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * NOW (this moment) and TODAY (its date, in the application's time zone).
 */
#[AutoconfigureTag(VariableProviderInterface::TAG)]
final class ClockVariables implements VariableProviderInterface
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function variables(): array
    {
        return [
            new VariableDefinition('NOW', 'rule.variable.now', ValueType::DateTime),
            new VariableDefinition('TODAY', 'rule.variable.today', ValueType::Date),
        ];
    }

    public function value(string $name): mixed
    {
        return match ($name) {
            'NOW' => $this->clock->now(),
            'TODAY' => $this->clock->now()->format('Y-m-d'),
            default => null,
        };
    }
}
