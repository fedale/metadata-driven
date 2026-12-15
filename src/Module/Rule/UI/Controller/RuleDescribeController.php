<?php

declare(strict_types=1);

namespace App\Module\Rule\UI\Controller;

use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\RuleDescriberInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleProblem;
use App\Module\Rule\Contract\RuleValidatorInterface;
use App\Module\Rule\UI\RuleEditorSchema;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The rule editor's sentence (rule_builder_controller.js): a rule and its schema in, the rule in
 * words and what is wrong with it out, from the same describer and validator as the server's.
 *
 * It reads nothing and changes nothing, so it takes the schema from the request: the labels it
 * returns are those it was sent. Any signed-in user may ask (security.yaml, ^/).
 */
final class RuleDescribeController extends AbstractController
{
    public function __construct(
        private readonly RuleValidatorInterface $validator,
        private readonly RuleDescriberInterface $describer,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('/rule/describe', name: 'rule_describe', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $data = json_decode($request->getContent(), true, 64, \JSON_THROW_ON_ERROR);
            if (!\is_array($data) || !\is_string($data['rule'] ?? null)) {
                throw new \InvalidArgumentException('The request has no rule.');
            }
            $schema = RuleEditorSchema::decode($data['schema'] ?? null);
        } catch (\JsonException|\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        try {
            // No rule is the rule that always holds, as the editor shows it.
            $rule = '' === trim($data['rule']) ? Group::all([]) : RuleJson::decodeString($data['rule']);
            $this->validator->assertValid($rule, $schema);
        } catch (InvalidRule $e) {
            return new JsonResponse(['description' => null, 'problems' => $this->problems($e->problems)]);
        }

        return new JsonResponse(['description' => $this->describer->describe($rule, $schema), 'problems' => []]);
    }

    /**
     * @param list<RuleProblem> $problems
     *
     * @return list<array{path: string, message: string}>
     */
    private function problems(array $problems): array
    {
        return array_map(fn (RuleProblem $problem): array => ['path' => $problem->path, 'message' => $this->messages->trans($problem->message)], $problems);
    }
}
