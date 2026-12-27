<?php

declare(strict_types=1);

namespace App\Module\Record\UI\View;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Contract\Dto\FormRecord;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordTextsInterface;
use App\Module\Record\UI\Grid\FileCell;
use App\Module\Record\UI\Grid\TagBadges;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Twig\Markup;

/**
 * The records read through a form as its view shows them: the form's structure, with the values
 * in place of the controls, written as the grid writes them.
 *
 * Left out: the service fields (they belong to no record), the fields a record comes without (a
 * password, those the reader may not read) and those whose condition the record does not meet.
 */
final readonly class FormViewFactory
{
    public function __construct(
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private FieldTypeRegistryInterface $fieldTypes,
        private RecordTextsInterface $texts,
        private FileStorageInterface $files,
        private FileCell $fileCell,
    ) {
    }

    public function create(FormNodeDto $root, FormRecord $record): FormViewNode
    {
        return $this->nodes($root, [$record])[0];
    }

    /**
     * The records of a node together: the names of those they point at are read once for all.
     *
     * @param list<FormRecord> $records
     *
     * @return list<FormViewNode>
     */
    private function nodes(FormNodeDto $node, array $records): array
    {
        $object = $this->metadata->getObject($node->object);
        $names = array_values(array_filter($node->fieldNames($object), $object->hasField(...)));
        $texts = $this->texts->ofRecords($object, array_map(static fn (FormRecord $record): RecordOutput => $record->record, $records), $names);

        $nodes = [];
        foreach ($records as $i => $record) {
            $values = $record->record->values;
            $fields = [];
            foreach ($names as $name) {
                $field = $object->field($name);
                if (!\array_key_exists($name, $values) || !self::applies($field, $values)) {
                    continue;
                }
                $fields[$name] = new FormViewField($name, $field->label, $this->value($field, $values[$name], $texts[$i][$name]));
            }
            $sections = [];
            foreach ($node->sections as $section) {
                $rows = $record->sections[$section->name] ?? [];
                $sections[$section->name] = $this->nodes($section, $rows instanceof FormRecord ? [$rows] : $rows);
            }
            $nodes[] = new FormViewNode($node, $fields, $sections);
        }

        return $nodes;
    }

    /**
     * Whether the record meets the field's condition; a field decided by one the reader may not
     * read is shown, as nothing tells them why it would not be.
     *
     * @param array<string, mixed> $values
     */
    private static function applies(FieldDefinitionDto $field, array $values): bool
    {
        return null === $field->condition || !\array_key_exists($field->condition->field, $values) || $field->appliesTo($values);
    }

    private function value(FieldDefinitionDto $field, mixed $value, string $text): string|Markup
    {
        return match ($this->fieldTypes->get($field->type)->widget($field->settings)->kind) {
            WidgetKind::Media => $this->fileLinks($field->name, $value),
            WidgetKind::Tags => TagBadges::render($value),
            WidgetKind::Email => '' === $text ? '' : self::link('mailto:'.$text, $text),
            // Never a javascript: link, whatever the record holds.
            WidgetKind::Url => 1 === preg_match('#^https?://#i', $text) ? self::link($text, $text) : $text,
            default => $text,
        };
    }

    private function fileLinks(string $field, mixed $value): Markup
    {
        $ids = array_values(array_filter(\is_array($value) ? $value : [$value], \is_string(...)));
        $files = [] === $ids ? [] : $this->files->findMany($ids);
        $held = [];
        foreach ($ids as $id) {
            $file = $files[strtolower($id)] ?? null;
            if (null !== $file) {
                $held[] = ['id' => $file->id, 'name' => $file->originalName, 'image' => $file->isImage()];
            }
        }

        return new Markup($this->fileCell->render($field, [$field.RecordGridSourceInterface::FILE_SUFFIX => $held]), 'UTF-8');
    }

    private static function link(string $url, string $text): Markup
    {
        return new Markup(\sprintf('<a href="%s">%s</a>', htmlspecialchars($url, \ENT_QUOTES), htmlspecialchars($text, \ENT_QUOTES)), 'UTF-8');
    }
}
