<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesRelatedObjects;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A record's form names the record a relation points at by its label to whom may read its
 * object, by its id to anyone else (phase 0 of docs/internal/field-permissions-plan.md).
 */
final class RelatedLabelsInFormsTest extends WebTestCase
{
    use CreatesRelatedObjects;
    use SignsIn;

    private KernelBrowser $client;

    private string $grace;

    private string $rex;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createRelatedObjects(self::getContainer());
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $this->grace = $records->create(new RecordInput('person', ['full_name' => 'Grace Hopper']))->id;
        $this->rex = $records->create(new RecordInput('pet', ['name' => 'Rex', 'owner' => $this->grace]))->id;
    }

    public function testTheOwnerByItsLabel(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('pet', RecordAction::Read), Permissions::record('person', RecordAction::Read)]);

        self::assertSame('Grace Hopper', $this->owner());
    }

    public function testTheOwnerByItsIdToWhomMayNotReadPeople(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('pet', RecordAction::Read)]);

        self::assertSame(RecordLabels::fallback($this->grace), $this->owner());
        self::assertStringNotContainsString('Hopper', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The text of the owner chosen on Rex's page.
     */
    private function owner(): string
    {
        $crawler = $this->client->request('GET', '/o/pet/'.$this->rex.'/edit');
        self::assertResponseIsSuccessful();

        return $crawler->filter(\sprintf('option[value="%s"][selected]', $this->grace))->text();
    }
}
