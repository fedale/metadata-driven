<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Rule;

use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleProblem;
use App\Module\Rule\UI\Form\RuleType;
use App\Tests\Unit\Module\Rule\RuleSchemas;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Twig\Environment;

/**
 * The rule field: the rule's JSON in a textarea for the visual editor to take over, the rule
 * read back on submit, and checked against the schema with each problem on its condition.
 */
final class RuleTypeTest extends KernelTestCase
{
    private const string RULE = '{"all":[{"field":"status","op":"in","value":["open","review"]},{"field":"owner","op":"eq","value":{"var":"CURRENT_USER"}}]}';

    public function testRendersTheRuleForTheEditorToTakeOver(): void
    {
        $form = $this->form(RuleJson::decodeString(self::RULE));

        $page = $this->render($form);

        $editor = $page->filter('.md-rule[data-controller="rule-builder"]');
        self::assertCount(1, $editor);
        // The textarea is what the form posts: the editor writes the JSON back into it.
        self::assertEquals(RuleJson::decodeString(self::RULE), RuleJson::decodeString($editor->filter('textarea[name="form[rule]"]')->text()));
        self::assertSame('/rule/describe', $editor->attr('data-rule-builder-describe-url-value'));
        $config = json_decode((string) $editor->attr('data-rule-builder-config-value'), true, 64, \JSON_THROW_ON_ERROR);
        self::assertSame(['value' => 'review', 'label' => 'In review'], self::at($config, 'fields', 1, 'choices', 1));
        self::assertSame(['name' => 'CURRENT_USER', 'label' => 'Current user', 'title' => 'Current user', 'type' => 'id'], self::at($config, 'variables', 0));
        self::assertSame(['contains', 'not_contains', 'empty', 'not_empty'], self::at($config, 'types', 'list'));
        self::assertSame('is one of', self::at($config, 'operators', 'in'));
        self::assertSame(5, self::at($config, 'maxDepth'));
        self::assertSame('Any of these conditions', self::at($config, 'texts', 'any'));
        self::assertSame('Status is one of Open, In review and Owner is Current user', trim($editor->filter('.md-rule__description')->text()));
    }

    public function testReadsTheSubmittedRule(): void
    {
        $form = $this->form();
        $form->submit(['rule' => self::RULE]);

        self::assertTrue($form->isValid());
        self::assertEquals(RuleJson::decodeString(self::RULE), $form->get('rule')->getData());

        $empty = $this->form(RuleJson::decodeString(self::RULE));
        $empty->submit(['rule' => '  ']);
        self::assertTrue($empty->isValid());
        self::assertNull($empty->get('rule')->getData(), 'No rule at all.');
    }

    public function testRefusesJsonThatIsNoRule(): void
    {
        $form = $this->form();
        $form->submit(['rule' => '{"all": [']);

        self::assertFalse($form->isValid());
        self::assertSame(['The rule is no valid JSON.'], $this->errors($form));
    }

    public function testPutsEachProblemOnItsCondition(): void
    {
        $form = $this->form();
        $form->submit(['rule' => '{"any":[{"field":"title","op":"eq","value":"Printer"},{"all":[{"field":"colour","op":"eq","value":"red"},{"field":"amount","op":"gt","value":"a lot"}]}]}']);

        self::assertFalse($form->isValid());
        self::assertSame(['There is no field "colour".', 'The value given to "amount" does not fit its type.'], $this->errors($form));
        $causes = array_map(static fn ($error): string => $error->getCause() instanceof RuleProblem ? $error->getCause()->path : '', iterator_to_array($form->get('rule')->getErrors()));
        self::assertSame(['1.0', '1.1'], $causes);

        $editor = $this->render($form)->filter('.md-rule');
        self::assertSame(
            [['path' => '1.0', 'message' => 'There is no field "colour".'], ['path' => '1.1', 'message' => 'The value given to "amount" does not fit its type.']],
            json_decode((string) $editor->attr('data-rule-builder-problems-value'), true, 64, \JSON_THROW_ON_ERROR),
        );
        self::assertCount(0, $editor->filter('.md-rule__description:not([hidden])'), 'No sentence for a rule that does not fit.');
    }

    /**
     * What decoded JSON holds at a path of keys.
     */
    private static function at(mixed $data, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function form(mixed $rule = null): FormInterface
    {
        return self::getContainer()->get(FormFactoryInterface::class)
            ->createBuilder(FormType::class, ['rule' => $rule], ['csrf_protection' => false])
            ->add('rule', RuleType::class, ['schema' => RuleSchemas::tickets()])
            ->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function render(FormInterface $form): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);

        return new Crawler($twig->createTemplate('{{ form_widget(form.rule) }}')->render(['form' => $form->createView()]));
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return list<string>
     */
    private function errors(FormInterface $form): array
    {
        return array_values(array_map(static fn ($error): string => $error->getMessage(), iterator_to_array($form->get('rule')->getErrors())));
    }
}
