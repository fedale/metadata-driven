<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use App\Module\Rule\Contract\VariableValues;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The variables of every provider. Holds nothing itself: each call asks the providers, so a worker
 * reusing this service across requests reads the current user anew, and the variables of the
 * current workspace (a provider's list may depend on it, as the portal's $MY_RECORD.<object> does;
 * such a provider keeps its own list per workspace).
 */
final class RuleVariables implements RuleVariablesInterface
{
    /**
     * @param iterable<VariableProviderInterface> $sources
     */
    public function __construct(
        #[AutowireIterator(VariableProviderInterface::TAG)]
        private readonly iterable $sources,
    ) {
    }

    public function definitions(): array
    {
        return array_values(array_map(static fn (array $entry): VariableDefinition => $entry[0], $this->gather()));
    }

    public function values(): VariableValues
    {
        $providers = $this->gather();

        return new VariableValues(static fn (string $name): mixed => isset($providers[$name]) ? $providers[$name][1]->value($name) : null);
    }

    /**
     * @return array<string, array{VariableDefinition, VariableProviderInterface}> by variable name
     */
    private function gather(): array
    {
        $providers = [];
        foreach ($this->sources as $source) {
            foreach ($source->variables() as $definition) {
                if (isset($providers[$definition->name])) {
                    throw new \LogicException(\sprintf('The variable "%s" is given by both %s and %s.', $definition->name, get_debug_type($providers[$definition->name][1]), get_debug_type($source)));
                }
                $providers[$definition->name] = [$definition, $source];
            }
        }

        return $providers;
    }
}
