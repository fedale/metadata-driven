<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\Access\Contract\Permissions;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Shared\Message\MessageTranslator;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The accounts' errors (UserException) in the user's language: translated by key in
 * translations/errors.<locale>.yaml, the English text without a translation.
 */
final class UserErrorsTranslationTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private string $email;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // An address per test: the password's throttling outlives the tests' transactions.
        $this->email = 'anna-'.bin2hex(random_bytes(4)).'@example.com';
    }

    public function testAWrongPasswordReadsInItalian(): void
    {
        self::signIn($this->client, $this->email);
        self::getContainer()->get(UserManagerInterface::class)->changeLocale($this->email, 'it');

        $this->client->request('GET', '/account/delete');
        $this->client->submitForm("Elimina l'account", ['email' => $this->email, 'password' => 'non è la password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', "Questa non è la password dell'account.");
    }

    public function testARefusalReadsInItalianWithItsReasons(): void
    {
        self::signIn($this->client, $this->email, [Permissions::SUPER_ADMIN_ROLE]);
        self::getContainer()->get(UserManagerInterface::class)->changeLocale($this->email, 'it');

        $this->client->request('GET', '/account/delete');
        $this->client->submitForm("Elimina l'account", ['email' => $this->email, 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', "L'account non può essere eliminato. È l'unico super admin del workspace");
    }

    public function testTheMessageStaysEnglishForTheLogsAndWithoutATranslation(): void
    {
        $error = InvalidUser::passwordTooShort(12);
        self::assertSame('The password must have at least 12 characters.', $error->getMessage());

        $messages = self::getContainer()->get(MessageTranslator::class);
        self::assertSame('La password deve avere almeno 12 caratteri.', $messages->trans($error->text, 'it'));
        self::assertSame('The password must have at least 12 characters.', $messages->trans($error->text, 'en'));
    }
}
