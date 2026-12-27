<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * What a new form may start from: an object, with all its fields, or a form view, whose layout is
 * copied. Only a proposal: a YAML for the editor, saved by nobody, with no link left to the view.
 *
 * A start is written "object:<name>" or "view:<object>.<name>", as in ?from=.
 */
final readonly class FormProposal
{
    /** The longest name of a form, less the room for a number after it. */
    private const int NAME_LENGTH = 46;

    public function __construct(
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public static function fromView(ObjectDefinitionDto $object, string $view): string
    {
        return \sprintf('view:%s.%s', $object->name, $view);
    }

    /**
     * @return array{objects: array<string, string>, views: array<string, string>} start => label
     */
    public function starts(): array
    {
        $starts = ['objects' => [], 'views' => []];
        foreach ($this->metadata->allObjects() as $object) {
            $starts['objects']['object:'.$object->name] = $object->labelPlural;
            foreach ($object->views as $view) {
                if (ViewKind::Form === $view->kind) {
                    $starts['views'][self::fromView($object, $view->name)] = $object->labelPlural.' · '.$view->name;
                }
            }
        }
        asort($starts['objects']);
        asort($starts['views']);

        return $starts;
    }

    /**
     * @return array{name: string, definition: string}|null null when there is no such start
     */
    public function propose(string $from): ?array
    {
        [$kind, $name] = [...explode(':', $from, 2), ''];
        [$objectName, $viewName] = [...explode('.', $name, 2), ''];
        if (!\in_array($kind, ['object', 'view'], true) || !$this->metadata->hasObject($objectName)) {
            return null;
        }
        $object = $this->metadata->getObject($objectName);
        if ('object' === $kind) {
            return '' === $viewName ? $this->proposal($object, ['fields' => array_keys($object->ownFields())]) : null;
        }
        foreach ($object->views as $view) {
            if (ViewKind::Form === $view->kind && $view->name === $viewName) {
                return $this->proposal($object, $this->laidOut($object, $view));
            }
        }

        return null;
    }

    /**
     * Every field, as the view shows them; named only when the view places a system one, which a form
     * shows only when named.
     *
     * @return array<string, mixed>
     */
    private function laidOut(ObjectDefinitionDto $object, ViewDefinitionDto $view): array
    {
        $own = array_keys($object->ownFields());
        $system = array_values(array_diff(ViewDefinitionDto::tokens($view->source), $own));

        return ([] === $system ? [] : ['fields' => [...$own, ...$system]]) + ['layout' => $view->source];
    }

    /**
     * @param array<string, mixed> $root
     *
     * @return array{name: string, definition: string}
     */
    private function proposal(ObjectDefinitionDto $object, array $root): array
    {
        $definition = ['label' => $object->labelSingular, 'object' => $object->name] + array_filter($root, static fn (mixed $value): bool => [] !== $value);

        return [
            'name' => $this->freeName($object->name),
            'definition' => Yaml::dump($definition, 1, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK),
        ];
    }

    private function freeName(string $like): string
    {
        $base = rtrim(substr($like, 0, self::NAME_LENGTH), '_');
        for ($free = $base, $i = 2; $this->metadata->hasForm($free); ++$i) {
            $free = $base.'_'.$i;
        }

        return $free;
    }
}
