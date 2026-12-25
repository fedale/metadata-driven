<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Dashboard\Application\DashboardCatalogue;
use App\Module\Dashboard\Application\DashboardCheck;
use App\Module\Dashboard\Application\DashboardProposal;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\TileContent;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the pages writing a dashboard share (dashboard/_editor.html.twig): its form, what it offers,
 * the previews and the proposals. There are two (config/services.yaml), as of DashboardCheck: the
 * administrators', on the whole model, and the one of a member's own dashboards, on what the member
 * may read. Who may use which is their controllers' to check.
 */
final readonly class DashboardEditor
{
    /** A new one: a title to write, and the tiles to add. */
    private const string EMPTY = "label: ''\ntiles: []\n";

    private const string EXAMPLE = <<<'YAML'
        label: Sales
        # description: What it is about
        # roles: [ROLE_SALES]                   # optional: every member when omitted
        # refresh: 5                            # optional: every how many minutes an open page is read again
        filters:                                # optional: shared by the tiles, chosen by the reader
          - name: period
            type: period                        # or record, choice
            label: Closed
            fields: { deal: closed_on }         # for each object, the field it is on
        tiles:
          - type: number                        # one number: count, or sum, avg, min or max of a field
            label: Open deals
            object: deal
            value: count
            filters:
              - { field: stage, operator: neq, value: won }
          - type: bar                           # also line (along a date) and pie
            label: Amount by month
            object: deal
            group_by: closed_on                 # or a related record's field: customer.city
            value: sum.amount
          - type: table                         # the records counted and measured by the values of a field
            label: Deals by month
            object: deal
            group_by: closed_on
            period: month                       # for a date: day, week, month, quarter or year
            values: [count, sum.amount]
          - type: records                       # some of the records, the newest first unless sorted
            label: Largest deals
            object: deal
            fields: [name, amount]
            sort: -amount
            limit: 5
            width: 12                           # of 12 columns
        YAML;

    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private DashboardCatalogue $catalogue,
        private DashboardProposal $proposal,
        private DashboardCheck $check,
        private DashboardTiles $tiles,
        private FormFactoryInterface $forms,
        private MessageTranslator $messages,
        private bool $personal = false,
    ) {
    }

    /**
     * What the editor offers, by the name its template gives it.
     *
     * @return array{objects: array<string, array<string, string>>, catalogue: array<string, mixed>, example: string}
     */
    public function offered(): array
    {
        return [
            'objects' => $this->objects(),
            'catalogue' => $this->catalogue->all(),
            'example' => $this->personal ? (string) preg_replace('/^# roles:.*\n/m', '', self::EXAMPLE) : self::EXAMPLE,
        ];
    }

    /**
     * What a dashboard can be proposed from.
     *
     * @return array{objects: array<string, string>, forms: array<string, string>} "from" => label
     */
    public function starts(): array
    {
        $starts = ['objects' => [], 'forms' => []];
        foreach ($this->metadata->allObjects() as $object) {
            $starts['objects']['object:'.$object->name] = $object->labelPlural;
        }
        foreach ($this->metadata->allForms() as $form) {
            $starts['forms']['form:'.$form->name] = $form->label;
        }
        asort($starts['objects']);
        asort($starts['forms']);

        return $starts;
    }

    /**
     * @param string $from one of starts(), or empty
     *
     * @return string|null its source; null when nothing was asked
     *
     * @throws NotFoundHttpException
     */
    public function proposed(string $from): ?string
    {
        [$kind, $name] = [...explode(':', $from, 2), ''];

        return match (true) {
            '' === $from => null,
            'object' === $kind && $this->metadata->hasObject($name) => $this->proposal->ofObject($name),
            'form' === $kind && $this->metadata->hasForm($name) => $this->proposal->ofForm($name),
            default => throw new NotFoundHttpException(\sprintf('There is nothing to propose a dashboard from: "%s".', $from)),
        };
    }

    /**
     * The first tile of a dashboard not saved yet, as its reader would see it, for
     * dashboard/admin/_preview.html.twig. Only reads, with the rights of whoever writes; what can't be
     * saved has its problems.
     *
     * @return array{tile: TileDefinition|null, content: TileContent|null, reason: Message|string|null, problems: list<string>}
     */
    public function preview(string $definition): array
    {
        $content = $reason = $tile = null;
        $problems = [];
        try {
            $tile = $this->check->verified($definition)->tiles[0];
            $content = $this->tiles->show($tile);
        } catch (InvalidDashboard $e) {
            // The only tile there is: its place says nothing.
            $problems = array_map(fn (Message $problem): string => (string) preg_replace('/\btiles\.1(\.|: )/', '', $this->messages->trans($problem)), $e->problems);
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        return ['tile' => $tile, 'content' => $content, 'reason' => $reason, 'problems' => $problems];
    }

    /**
     * @param string|null $source null for an empty dashboard
     * @param bool        $named  whether to ask its name: the identity of a workspace's dashboard, set at
     *                            creation only
     *
     * @return FormInterface<mixed>
     */
    public function form(?string $source, bool $named = false, ?string $name = null): FormInterface
    {
        $source ??= self::EMPTY;
        $builder = $this->forms->createNamedBuilder('dashboard', FormType::class, $named ? ['name' => $name, 'definition' => $source] : ['definition' => $source]);
        if ($named) {
            $builder->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.dashboard.name_help']);
        }

        return $builder
            ->add('definition', TextareaType::class, [
                'label' => 'admin.form.definition',
                'attr' => ['rows' => 24, 'class' => 'md-code-input', 'spellcheck' => 'false'],
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    public function deleteForm(string $action): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_dashboard', FormType::class, null, ['action' => $action])->getForm();
    }

    /**
     * Whether it could be saved; otherwise the form has the errors.
     *
     * @param FormInterface<mixed> $form
     * @param \Closure(): void     $save
     */
    public function saved(FormInterface $form, \Closure $save): bool
    {
        try {
            $save();

            return true;
        } catch (InvalidDashboard $e) {
            $input = $form->get($e->ofName ? 'name' : 'definition');
            foreach ($e->problems as $problem) {
                $input->addError(new FormError($this->messages->trans($problem)));
            }
        }

        return false;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    public static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }

    /**
     * Every object by name, with the types of its fields: what a tile may name.
     *
     * @return array<string, array<string, string>> object => field => type
     */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $objects[$object->name] = [];
            foreach ($object->fields as $name => $field) {
                $objects[$object->name][$name] = $field->type;
            }
        }
        ksort($objects);

        return $objects;
    }
}
