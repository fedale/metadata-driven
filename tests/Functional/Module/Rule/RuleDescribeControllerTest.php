<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Rule;

use App\Module\Rule\UI\RuleEditorSchema;
use App\Tests\Support\SignsIn;
use App\Tests\Unit\Module\Rule\RuleSchemas;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The rule editor's sentence: the rule in words, or what is wrong with it, condition by condition.
 */
final class RuleDescribeControllerTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    public function testDescribesARuleWithTheLabelsItWasSent(): void
    {
        self::signIn($this->client, 'ada@example.com');

        $answer = $this->describe('{"all":[{"field":"status","op":"in","value":["open","closed"]},{"field":"due","op":"lt","value":{"var":"TODAY"}}]}');

        self::assertSame(['description' => 'Status is one of Open, Closed and Due is less than Today', 'problems' => []], $answer);
        self::assertSame(['description' => 'Always', 'problems' => []], $this->describe(''), 'No rule always holds.');
    }

    public function testSaysWhatIsWrongWhereItIs(): void
    {
        self::signIn($this->client, 'ada@example.com');

        self::assertSame(
            ['description' => null, 'problems' => [['path' => '1', 'message' => 'The operator "contains" does not apply to "amount".']]],
            $this->describe('{"all":[{"field":"title","op":"empty"},{"field":"amount","op":"contains","value":"3"}]}'),
        );
        self::assertSame(
            ['description' => null, 'problems' => [['path' => '', 'message' => 'The rule is no valid JSON.']]],
            $this->describe('{"all":'),
        );
    }

    public function testAnswersInTheUsersLanguage(): void
    {
        self::signIn($this->client, 'ada@example.com');
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'it');

        $answer = $this->describe('{"field":"colour","op":"eq","value":"red"}');

        self::assertSame([['path' => '', 'message' => 'Non c\'è nessun campo "colour".']], $answer['problems']);
    }

    public function testRefusesARequestWithoutRuleOrSchema(): void
    {
        self::signIn($this->client, 'ada@example.com');

        $this->client->request('POST', '/rule/describe', server: ['CONTENT_TYPE' => 'application/json'], content: '{"rule": "", "schema": {"fields": [{"name": "x", "label": "X", "type": "colour"}]}}');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/rule/describe', server: ['CONTENT_TYPE' => 'application/json'], content: 'not json');
        self::assertResponseStatusCodeSame(400);
    }

    public function testIsForSignedInUsersOnly(): void
    {
        $this->client->request('POST', '/rule/describe', server: ['CONTENT_TYPE' => 'application/json'], content: '{"rule": ""}');

        self::assertResponseRedirects('/login');
    }

    /**
     * @return array<mixed>
     */
    private function describe(string $rule): array
    {
        $schema = RuleEditorSchema::encode(RuleSchemas::tickets(), static fn (string $label): string => $label);
        $this->client->request('POST', '/rule/describe', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['rule' => $rule, 'schema' => $schema], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }
}
