<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Twig;

use App\Module\Block\Contract\BlockRendererInterface;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;

/**
 * Renders the layout of a form view: each {field} token becomes the row of that field.
 *
 * The rows placed by the layout are marked rendered, so form_rest() afterwards prints
 * only the fields the layout leaves out. A token for a field the form lacks is dropped. A {block:name}
 * token becomes that block, if whoever is signed in sees any of it.
 */
final readonly class RecordFormLayout
{
    /**
     * The tokens of the fields and of the blocks, read at once: what takes the place of one is never read
     * for others. A tag is skipped whole: a text translated into an attribute places nothing there.
     */
    private const string TOKENS = '/<[^>]*>(*SKIP)(*FAIL)|\{\s*(?<block>block:)?(?<name>[a-z][a-z0-9_]*)\s*\}/';

    public function __construct(
        private BlockRendererInterface $blocks,
    ) {
    }

    /**
     * @param string $layout sanitized when the view was saved: printed as it is
     */
    #[AsTwigFunction('record_form_layout', needsEnvironment: true, isSafe: ['html'])]
    public function render(Environment $twig, FormView $form, string $layout): string
    {
        $renderer = $twig->getRuntime(FormRenderer::class);

        return $this->place($layout, static fn (string $name): string => isset($form[$name]) ? $renderer->searchAndRenderBlock($form[$name], 'row') : '', true);
    }

    /**
     * Renders the layout of a node of a form: a token becomes the row of a field
     * (under "values") or of a service field (under "service"), or the section already rendered
     * under that name. The rows placed are marked rendered, as above.
     *
     * @param string                            $layout   sanitized when the form was saved: printed as it is
     * @param array<string, string|\Stringable> $sections the HTML of each section, by name
     * @param bool                              $blocks   whether it is on a page of the workspace, which alone
     *                                                    has blocks: a portal's has none
     */
    #[AsTwigFunction('form_node_layout', needsEnvironment: true, isSafe: ['html'])]
    public function renderFormNode(Environment $twig, FormView $node, string $layout, array $sections, bool $blocks = false): string
    {
        $renderer = $twig->getRuntime(FormRenderer::class);

        return $this->place($layout, static function (string $name) use ($renderer, $node, $sections): string {
            foreach (['values', 'service'] as $group) {
                if (isset($node[$group]) && isset($node[$group][$name])) {
                    return $renderer->searchAndRenderBlock($node[$group][$name], 'row');
                }
            }

            return (string) ($sections[$name] ?? '');
        }, $blocks);
    }

    /**
     * The layout of a node on a form's view: a token becomes the part rendered under that name,
     * a field with its value or a section; nothing for one the view leaves out.
     *
     * @param string                            $layout sanitized when the form was saved: printed as it is
     * @param array<string, string|\Stringable> $parts  the HTML of each field and section, by name
     */
    #[AsTwigFunction('form_view_layout', isSafe: ['html'])]
    public function renderFormView(string $layout, array $parts): string
    {
        return $this->place($layout, static fn (string $name): string => (string) ($parts[$name] ?? ''), true);
    }

    /**
     * @param \Closure(string): string $field the HTML of what a name stands for
     */
    private function place(string $layout, \Closure $field, bool $blocks): string
    {
        return (string) preg_replace_callback(
            self::TOKENS,
            fn (array $token): string => match (true) {
                '' === $token['block'] => $field($token['name']),
                $blocks => $this->blocks->render($token['name']),
                default => '',
            },
            $layout,
        );
    }
}
