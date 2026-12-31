<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\SystemLog;

use App\Shared\Infrastructure\SystemLog\GivenInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;

final class GivenInputTest extends TestCase
{
    #[DataProvider('values')]
    public function testASecretInsideAValueIsMasked(mixed $given, mixed $logged): void
    {
        $command = (new Command('some:command'))->addArgument('what', \is_array($given) ? InputArgument::IS_ARRAY : InputArgument::REQUIRED);

        self::assertSame(['what' => $logged], GivenInput::of($command, new ArrayInput(['what' => $given], $command->getDefinition())));
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function values(): iterable
    {
        yield 'an answer of a form' => [['name=Ada', 'password=hunter2'], ['name=Ada', 'password=***']];
        yield 'the line of another command' => [['user:create', 'ada@example.com', '--password=hunter2'], ['user:create', 'ada@example.com', '--password=***']];
        yield 'its value after the option' => [['user:create', '--password', 'hunter2', '--must-change'], ['user:create', '--password', '***', '--must-change']];
        yield 'the setting of another command' => [['setting:set', 'app.mail_password', 'hunter2'], ['setting:set', 'app.mail_password', '***']];
        yield 'an answer in the line of another command' => [['workflow:run', '--input=password=hunter2'], ['workflow:run', '--input=password=***']];
        yield 'JSON after a name' => ['config={"password":"hunter2"}', 'config={"password":"***"}'];
        yield 'an address with a query' => ['https://u:hunter2@example.com/?a=b', 'https://***@example.com/?a=b'];
        yield 'an address whose password has a "="' => ['https://u:hunter2=@example.com/', 'https://***@example.com/'];
        yield 'the same, given to an option' => [['--url=https://u:hunter2=@example.com/'], ['--url=https://***@example.com/']];
        yield 'a name with brackets' => ['smtp[password]=hunter2', 'smtp[password]=***'];
        yield 'JSON with an address and a secret' => ['{"url":"https://u:p@example.com","a":"b@c","password":"hunter2"}', '{"url":"https://***@example.com","a":"b@c","password":"***"}'];
        yield 'a token in the query of an address' => ['https://example.com/index.json?v=1&token=hunter2&x=y', 'https://example.com/index.json?v=1&token=***&x=y'];
        yield 'a user named like a secret' => ['https://x-access-token:hunter2=@example.com/', 'https://***@example.com/'];
        yield 'a path with a name' => ['config/api_key=hunter2', 'config/api_key=***'];
        yield 'a JSON list' => ['["a=b","--password","hunter2"]', '["a=b","--password","***"]'];
        yield 'JSON' => ['{"host":"a","smtp":{"password":"hunter2"}}', '{"host":"a","smtp":{"password":"***"}}'];
        yield 'JSON with the credentials of an address' => ['{"url":"https://u:hunter2@example.com"}', '{"url":"https://***@example.com"}'];
        yield 'JSON without secrets, as typed' => ['{ "maxLength": 100 }', '{ "maxLength": 100 }'];
        yield 'an ordinary value' => ['a = b', 'a = b'];
    }
}
