<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Preference;

use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\BrandingInterface;
use App\Module\Preference\Contract\HeaderHeight;
use App\Module\Preference\Contract\LayoutWidth;
use App\Module\Preference\Contract\PageStyle;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceSwitcher;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * A workspace's branding (/admin/settings/branding): its style, its colour, its files, its public
 * note, shown in its pages and on its sign-in page; its files served to anyone. And its layout
 * ("Layout"): the pages' width and the header's height, as the layout tokens' values.
 */
final class BrandingTest extends WebTestCase
{
    use SignsIn;

    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" onload="alert(1)"><script>alert(2)</script><rect width="40" height="40" fill="#fff"/></svg>';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel for the whole test: the branding's storage is in memory (flysystem.yaml).
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testTheAdminBrandsTheWorkspace(): void
    {
        self::signInAsSuperAdmin($this->client);
        $form = $this->brandingForm();
        // A colour picked unchecks "No color" (the gridview-color controller; by hand here).
        $this->checkbox($form, 'branding[color][none]')->untick();
        $form['branding[color][color]'] = '#6644FF';
        $form['branding[note]'] = '**Welcome** to Acme. <script>alert(3)</script> [Help](https://example.com) [bad](javascript:alert(4))';
        $this->upload($form, 'logo', $this->file('svg', self::SVG));
        $this->upload($form, 'favicon', $this->image(32, 32));
        $this->upload($form, 'background', $this->image(2400, 1200));
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/settings/branding', 303);

        $branding = self::getContainer()->get(BrandingInterface::class)->current();
        self::assertSame('#6644ff', $branding->color);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\.svg$/', (string) $branding->file(BrandingFile::Logo));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\.png$/', (string) $branding->file(BrandingFile::Favicon));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\.webp$/', (string) $branding->file(BrandingFile::Background));

        // The pages: the colour on <body> with the text on it, the favicon, the logo in the top bar.
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorExists('body[data-md-brand][style*="--md-brand: #6644ff"][style*="--md-brand-text: #ffffff"]');
        $logo = (string) $crawler->filter('.md-topbar__brand--logo img')->attr('src');
        self::assertStringStartsWith('/branding/logo/', $logo);
        self::assertSelectorTextContains('.md-topbar__brand--logo', 'Default');
        self::assertStringStartsWith('/branding/favicon/', (string) $crawler->filter('link[rel="icon"]')->attr('href'));

        // The logo, to anyone: sanitized, served with a policy that runs nothing, kept for good.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $logo);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/svg+xml');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('sandbox', (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('immutable', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $svg = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('<rect', $svg);
        self::assertStringNotContainsString('script', $svg);
        self::assertStringNotContainsString('onload', $svg);

        // The background, made narrower and WebP.
        $this->client->request('GET', '/branding/background/'.$branding->file(BrandingFile::Background));
        self::assertResponseHeaderSame('Content-Type', 'image/webp');
        $size = getimagesizefromstring((string) $this->client->getInternalResponse()->getContent());
        self::assertIsArray($size);
        self::assertSame([1920, 960], [$size[0], $size[1]]);

        // The sign-in page: the backdrop, the logo, the note made safe.
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/branding/background/', (string) $crawler->filter('.md-login__backdrop')->attr('style'));
        self::assertSelectorExists('.md-login__card .md-brand-logo img[src="'.$logo.'"]');
        self::assertSelectorTextContains('.md-login__note strong', 'Welcome');
        self::assertSelectorExists('.md-login__note a[href="https://example.com"]');
        self::assertSelectorNotExists('.md-login__note a[href^="javascript"]');
        self::assertSelectorNotExists('.md-login__note script');
        self::assertStringContainsString('&lt;script&gt;', (string) $crawler->filter('.md-login__note')->html());
    }

    public function testAFileIsReplacedOrRemovedAndTheOldOneIsGone(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->branding()->changeFile(BrandingFile::Logo, $this->image(40, 40));
        $old = (string) $this->branding()->current()->file(BrandingFile::Logo);

        $form = $this->brandingForm();
        $this->upload($form, 'logo', $this->file('svg', self::SVG));
        $this->client->submit($form);
        $new = (string) $this->branding()->current()->file(BrandingFile::Logo);
        self::assertNotSame($old, $new);
        $this->client->request('GET', '/branding/logo/'.$old);
        self::assertResponseStatusCodeSame(404);

        $form = $this->brandingForm();
        $this->checkbox($form, 'branding[remove_logo]')->tick();
        $this->client->submit($form);
        self::assertNull($this->branding()->current()->file(BrandingFile::Logo));
        $this->client->request('GET', '/branding/logo/'.$new);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.md-topbar__brand--logo');
    }

    public function testRefusesAFileOfAnotherTypeOrTooBig(): void
    {
        self::signInAsSuperAdmin($this->client);
        $form = $this->brandingForm();
        $this->upload($form, 'logo', $this->file('txt', 'not a picture'));
        $this->upload($form, 'favicon', $this->image(400, 400, noise: true));
        $this->checkbox($form, 'branding[color][none]')->untick();
        $form['branding[color][color]'] = '#123456';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#branding-logo', 'This file is not one of these: SVG, PNG.');
        self::assertSelectorTextContains('#branding-favicon', 'This file is too big: 100 KB at most.');
        // The rest is saved.
        self::assertSame('#123456', $this->branding()->current()->color);
        self::assertNull($this->branding()->current()->file(BrandingFile::Logo));
    }

    public function testTheAdminChoosesTheStyle(): void
    {
        self::signInAsSuperAdmin($this->client);
        // None chosen: the standard one selected, no style on <body>.
        $crawler = $this->client->request('GET', '/admin/settings/branding');
        self::assertSelectorNotExists('body[data-md-style]');
        self::assertSame('standard', $crawler->filter('#branding_style option[selected]')->attr('value'));
        self::assertSelectorTextContains('#branding_style option[value="editorial"]', 'Editorial');

        $form = $crawler->selectButton('Save branding')->form();
        $form['branding[style]'] = 'editorial';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/settings/branding', 303);
        self::assertSame(PageStyle::Editorial, $this->branding()->current()->style);

        // Every page of the workspace, the sign-in page too: the style on <body>, beside the colour.
        $this->client->request('GET', '/');
        self::assertSelectorExists('body[data-md-style="editorial"]');
        $jar = $this->client->getCookieJar();
        $session = $jar->all();
        $jar->clear();
        $this->client->request('GET', '/login');
        self::assertSelectorExists('body[data-md-style="editorial"]');
        foreach ($session as $cookie) {
            $jar->set($cookie);
        }

        // Back to the standard one: nothing kept, nothing on <body>.
        $form = $this->brandingForm();
        $form['branding[style]'] = 'standard';
        $this->client->submit($form);
        self::assertNull($this->branding()->current()->style);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('body[data-md-style]');
    }

    public function testTheAdminChoosesTheLayout(): void
    {
        self::signInAsSuperAdmin($this->client);
        // None chosen: the standard ones, the stylesheet's defaults, nothing on <body>.
        $crawler = $this->client->request('GET', '/admin/settings/layout');
        self::assertSelectorNotExists('body[style]');
        self::assertSame('standard', $crawler->filter('#layout_width option[selected]')->attr('value'));
        self::assertSelectorTextContains('#layout_width option[value="wide"]', 'Wide · 1600 px');
        self::assertSame('20', $crawler->filter('#layout_search_threshold')->attr('value'));

        $form = $crawler->selectButton('Save layout')->form();
        $form['layout[width]'] = 'full';
        $form['layout[header_height]'] = 'tall';
        $form['layout[search_threshold]'] = '-1';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $form = $this->client->getCrawler()->selectButton('Save layout')->form();
        $form['layout[search_threshold]'] = '5';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/settings/layout', 303);
        self::assertSame(LayoutWidth::Full, $this->branding()->current()->layoutWidth);
        self::assertSame(HeaderHeight::Tall, $this->branding()->current()->headerHeight);
        self::assertSame(5, $this->branding()->current()->searchThreshold);

        // Every page of the workspace: the tokens' values on <body>, where app.css defines them.
        $this->client->request('GET', '/');
        self::assertSelectorExists('body.md-layout[style="--md-layout-max-width: 100%; --md-header-height: 5rem;"]');

        // Back to the standard ones: nothing kept, nothing on <body>.
        $form = $this->client->request('GET', '/admin/settings/layout')->selectButton('Save layout')->form();
        $form['layout[width]'] = 'standard';
        $form['layout[header_height]'] = 'standard';
        $form['layout[search_threshold]'] = '';
        $this->client->submit($form);
        self::assertNull($this->branding()->current()->layoutWidth);
        self::assertNull($this->branding()->current()->headerHeight);
        self::assertNull($this->branding()->current()->searchThreshold);
        self::assertSame(20, $this->branding()->current()->searchThreshold());
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('body[style]');
    }

    public function testOnlyWhoHoldsThePermissionSeesThePreviewAndTheConsoleHasNoBranding(): void
    {
        $this->branding()->changeColor('#ffcc00');
        self::signIn($this->client, 'bea@example.com');
        $this->client->request('GET', '/admin/settings/sign-in');
        self::assertResponseStatusCodeSame(403);
        // A light colour: black text on it.
        $this->client->request('GET', '/');
        self::assertSelectorExists('body[style*="--md-brand-text: #000000"]');

        $this->client->getCookieJar()->clear();
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/settings/sign-in');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form fieldset.md-login__fields[disabled]');

        // The console: no workspace, no branding, no branding section on its settings.
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://console.localhost');
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('body[data-md-brand]');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
        $this->client->request('GET', '/console/settings');
        self::assertSelectorNotExists('#branding');
        self::getContainer()->get(WorkspaceSwitcher::class)->leave();
    }

    public function testTheCommandsSetAndClearTheBranding(): void
    {
        $application = new Application(self::bootKernel());
        $set = new CommandTester($application->find('branding:set'));
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'color', 'value' => '#00AA88']));
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'logo', 'value' => $this->image(40, 40)]));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'color', 'value' => 'green']));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'logo', 'value' => '/no/such/file.png']));
        self::assertSame('#00aa88', $this->branding()->current()->color);
        self::assertNotNull($this->branding()->current()->file(BrandingFile::Logo));

        // The style: a known one only; standard is kept as none.
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'style', 'value' => 'soft']));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'style', 'value' => 'neon']));
        self::assertSame(PageStyle::Soft, $this->branding()->current()->style);

        // The layout: one setting at a time, the other kept.
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'layout_width', 'value' => 'wide']));
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'header_height', 'value' => 'compact']));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'layout_width', 'value' => '1500px']));
        self::assertSame(LayoutWidth::Wide, $this->branding()->current()->layoutWidth);
        self::assertSame(HeaderHeight::Compact, $this->branding()->current()->headerHeight);
        self::assertSame(Command::SUCCESS, $set->execute(['part' => 'search_threshold', 'value' => '8']));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'search_threshold', 'value' => 'many']));
        self::assertSame(Command::INVALID, $set->execute(['part' => 'search_threshold', 'value' => '5000']));
        self::assertSame(8, $this->branding()->current()->searchThreshold);

        $clear = new CommandTester($application->find('branding:clear'));
        self::assertSame(Command::SUCCESS, $clear->execute(['part' => 'style']));
        self::assertNull($this->branding()->current()->style);
        self::assertSame(Command::SUCCESS, $clear->execute(['part' => 'logo']));
        self::assertNull($this->branding()->current()->file(BrandingFile::Logo));
        self::assertSame(Command::SUCCESS, $clear->execute(['part' => 'layout_width']));
        self::assertNull($this->branding()->current()->layoutWidth);
        self::assertSame(HeaderHeight::Compact, $this->branding()->current()->headerHeight);
        self::assertSame(Command::SUCCESS, $clear->execute(['part' => 'search_threshold']));
        self::assertNull($this->branding()->current()->searchThreshold);
    }

    private function brandingForm(): Form
    {
        $crawler = $this->client->request('GET', '/admin/settings/branding');
        self::assertResponseIsSuccessful();

        return $crawler->selectButton('Save branding')->form();
    }

    private function upload(Form $form, string $kind, string $path): void
    {
        $field = $form['branding['.$kind.']'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($path);
    }

    private function checkbox(Form $form, string $name): ChoiceFormField
    {
        $field = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $field);

        return $field;
    }

    private function branding(): WorkspaceBranding
    {
        return self::getContainer()->get(WorkspaceBranding::class);
    }

    /**
     * A PNG; with noise, one that compresses badly (a big file).
     *
     * @param positive-int $width
     * @param positive-int $height
     */
    private function image(int $width, int $height, bool $noise = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 30, 120, 200));
        if ($noise) {
            for ($x = 0; $x < $width; ++$x) {
                for ($y = 0; $y < $height; ++$y) {
                    imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
                }
            }
        }
        $path = $this->file('png', '');
        imagepng($image, $path);

        return $path;
    }

    private function file(string $extension, string $content): string
    {
        $path = sys_get_temp_dir().'/branding_test_'.bin2hex(random_bytes(4)).'.'.$extension;
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
