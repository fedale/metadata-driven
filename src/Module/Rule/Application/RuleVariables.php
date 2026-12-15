<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use App\Module\Rule\Contract\VariableValues;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The variables of every provider. Holds no value itself: values() asks the providers each time
 * it is called, so a worker reusing this service across requests reads the current user anew.
 */
final class RuleVariables implements RuleVariablesInterface
{
    /** @var array<string, VariableProviderInterface>|null by variable name, gathered once */
    private ?array $providers = null;

    /** @var list<VariableDefinition> */
    private array $definitions = [];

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
        $this->gather();

        return $this->definitions;
    }

    public function values(): VariableValues
    {
        $providers = $this->gather();

        return new VariableValues(static fn (string $name): mixed => isset($providers[$name]) ? $providers[$name]->value($name) : null);
    }

    /**
     * @return array<string, VariableProviderInterface>
     */
    private function gather(): array
    {
        if (null !== $this->providers) {
            return $this->providers;
        }
        $providers = [];
        foreach ($this->sources as $source) {
            foreach ($source->variables() as $definition) {
                if (isset($providers[$definition->name])) {
                    throw new \LogicException(\sprintf('The variable "%s" is given by both %s and %s.', $definition->name, get_debug_type($providers[$definition->name]), get_debug_type($source)));
                }
                $providers[$definition->name] = $source;
                $this->definitions[] = $definition;
            }
        }

        return $this->providers = $providers;
    }
}
