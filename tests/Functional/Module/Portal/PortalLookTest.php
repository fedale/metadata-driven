<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Tests\Support\CreatesPortalCustomers;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * The portal's look (phase 5 of docs/internal/portal-plan.md): the workspace's branding on the
 * portal's pages, its sign-in and sign-up with the foreground picture and the public note as the
 * back office's sign-in; the workspace's colour in the emails.
 */
final class PortalLookTest extends WebTestCase
{
    use CreatesPortalCustomers;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createCustomers(self::getContainer());
    }

    public function testTheSignInWearsTheWorkspacesBranding(): void
    {
        $branding = self::getContainer()->get(WorkspaceBranding::class);
        $branding->changeNote('**Welcome** to the Acme customer area.');
        $branding->changeFile(BrandingFile::Foreground, $this->image());

        $this->client->request('GET', '/portal/customer/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-login__note strong', 'Welcome');
        self::assertSelectorExists('.md-login--with-picture img.md-login__picture');

        // The other pages of the portal: the card only.
        $this->client->request('GET', '/portal/customer/password/forgot');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-login__note');
        self::assertSelectorNotExists('.md-login__picture');
    }

    public function testTheEmailsWearTheWorkspacesColour(): void
    {
        $container = self::getContainer();
        $customer = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');

        $container->get(PortalAccess::class)->give('customer', $customer);
        $plain = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $plain);
        self::assertStringContainsString('background-color: #2563eb; color: #ffffff', (string) $plain->getHtmlBody());
        self::assertStringNotContainsString('border-top: 4px', (string) $plain->getHtmlBody());

        // A light colour: the text on it black.
        $container->get(WorkspaceBranding::class)->changeColor('#FFCC00');
        $container->get('mailer.message_logger_listener')->reset();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com'));
        $branded = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $branded);
        self::assertStringContainsString('background-color: #ffcc00; color: #000000', (string) $branded->getHtmlBody());
        self::assertStringContainsString('border-top: 4px solid #ffcc00', (string) $branded->getHtmlBody());
    }

    private function image(): string
    {
        $image = imagecreatetruecolor(60, 40);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 59, 39, (int) imagecolorallocate($image, 30, 120, 200));
        $path = tempnam(sys_get_temp_dir(), 'portal-look');
        self::assertIsString($path);
        imagepng($image, $path);

        return $path;
    }
}
