<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;

/**
 * The profile photo of the account page: uploaded, cropped to squares, shown in the top bar and
 * the members' list, replaced, removed.
 */
final class AccountPhotoTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel for the whole test: the photos' storage is in memory (flysystem.yaml).
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testUploadsAPhotoCroppedToSquares(): void
    {
        $this->client->request('GET', '/account');
        self::assertSelectorExists('.md-topbar .md-avatar--initials');

        $this->upload($this->image(400, 300, 'png'));
        self::assertResponseRedirects('/account', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Profile saved.');

        $small = (string) $crawler->filter('.md-topbar img.md-avatar')->attr('src');
        $large = (string) $crawler->filter('.md-account__header img.md-avatar')->attr('src');
        self::assertMatchesRegularExpression('~^/account/photo/[0-9a-f-]{36}/[0-9a-f]{16}/small$~', $small);
        self::assertSame([256, 256], $this->dimensions($large));
        self::assertSame([64, 64], $this->dimensions($small));
        self::assertResponseHeaderSame('Content-Type', 'image/webp');
        self::assertStringContainsString('immutable', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // The members' list shows it too.
        $this->client->request('GET', '/admin/members');
        self::assertSelectorExists('.md-member__name img.md-avatar');
    }

    public function testANewPhotoReplacesTheOldOneAndRemovingItBringsTheInitialsBack(): void
    {
        $this->upload($this->image(300, 300, 'jpeg'));
        $first = (string) $this->client->followRedirect()->filter('.md-account__header img.md-avatar')->attr('src');

        $this->upload($this->image(500, 200, 'png'));
        $second = (string) $this->client->followRedirect()->filter('.md-account__header img.md-avatar')->attr('src');
        self::assertNotSame($first, $second);
        $this->client->request('GET', $first);
        self::assertResponseStatusCodeSame(404, 'The old photo is gone.');

        $this->client->request('GET', '/account');
        $this->client->submitForm('Remove');
        self::assertResponseRedirects('/account', 303);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-account__header .md-avatar--initials');
        self::assertSelectorTextContains('.md-account__header .md-avatar--initials', 'AL');
        $this->client->request('GET', $second);
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePhotoAndTheNameAreSavedTogether(): void
    {
        $crawler = $this->client->request('GET', '/account');
        $form = $crawler->selectButton('Save profile')->form(['profile[first_name]' => 'Ada', 'profile[last_name]' => 'Byron']);
        $field = $form['profile[photo]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($this->image(200, 200, 'png'));
        $this->client->submit($form);
        self::assertResponseRedirects('/account', 303);

        $profile = self::getContainer()->get(UserManagerInterface::class)->profile('admin@example.com');
        self::assertNotNull($profile->photo);
        self::assertSame(['Ada', 'Byron'], [$profile->firstName, $profile->lastName]);
    }

    public function testARefusedPhotoLeavesTheNameUnsaved(): void
    {
        $crawler = $this->client->request('GET', '/account');
        $form = $crawler->selectButton('Save profile')->form(['profile[first_name]' => 'Grace']);
        $field = $form['profile[photo]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($this->file('txt', 'not a picture at all'));
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('profile[first_name]', 'Grace', 'What was typed stays on the page.');

        self::assertNotSame('Grace', self::getContainer()->get(UserManagerInterface::class)->profile('admin@example.com')->firstName);
    }

    public function testRefusesWhatIsNoPicture(): void
    {
        $text = $this->file('txt', 'not a picture at all');
        $this->upload($text);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#photo', 'Send a JPEG, PNG or WebP picture.');

        // A PNG by its header, cut short: GD cannot decode it.
        $png = (string) file_get_contents($this->image(400, 400, 'png'));
        $this->upload($this->file('png', substr($png, 0, 120)));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#photo .gv-form-error, #photo .invalid-feedback, #photo ul li');

        self::assertNull(self::getContainer()->get(UserManagerInterface::class)->profile('admin@example.com')->photo);
    }

    public function testThePhotosAreForTheSignedInOnly(): void
    {
        $this->upload($this->image(100, 100, 'png'));
        $src = (string) $this->client->followRedirect()->filter('.md-account__header img.md-avatar')->attr('src');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $src);
        self::assertResponseRedirects('/login', 302);
    }

    private function upload(string $path): void
    {
        $crawler = $this->client->request('GET', '/account');
        $form = $crawler->selectButton('Save profile')->form();
        $field = $form['profile[photo]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($path);
        $this->client->submit($form);
    }

    /**
     * @return array{int, int}
     */
    private function dimensions(string $src): array
    {
        $this->client->request('GET', $src);
        self::assertResponseIsSuccessful();
        $size = getimagesizefromstring((string) $this->client->getResponse()->getContent());
        self::assertIsArray($size);

        return [$size[0], $size[1]];
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function image(int $width, int $height, string $type): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 30, 120, 200));
        $path = $this->file($type, '');
        'png' === $type ? imagepng($image, $path) : imagejpeg($image, $path);

        return $path;
    }

    private function file(string $extension, string $content): string
    {
        $path = sys_get_temp_dir().'/account_photo_test_'.bin2hex(random_bytes(4)).'.'.$extension;
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
