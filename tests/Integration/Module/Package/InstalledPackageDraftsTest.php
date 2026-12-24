<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Package\Application\Draft\DraftRefused;
use App\Module\Package\Application\Draft\ExportedDraft;
use App\Module\Package\Application\Draft\InstalledPackageDrafts;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * An installed package written back as a draft: its seeds, whose records are data, and what a
 * rename by hand does to them.
 */
final class InstalledPackageDraftsTest extends KernelTestCase
{
    private const string OWNER = 'admin@example.com';

    private const array FILES = [
        'package.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Package
            id: acme/tools
            spec:
              version: 1.0.0
              label: Tools
              license: proprietary
              requires: { format: metadata-driven/v2 }
              resources: ['objects/tool.yaml', 'seeds/*.yaml']
            YAML,
        'objects/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.tool
            spec:
              name: tool
              label: Tool
              plural: Tools
              label_field: acme.tool.code
              fields:
                - { id: acme.tool.code, name: code, type: text, label: Code, required: true, unique: true }
                - { id: acme.tool.cost, name: cost, type: number, label: Cost }
                - { id: acme.tool.note, name: note, type: text, label: Note }
            YAML,
        'seeds/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Seed
            id: acme.seed.tool
            spec: { object: acme.tool, key: code, mode: managed, source: seeds/tools.csv }
            YAML,
        'seeds/tools.csv' => "code,cost,note\nHAM,10,\"Heavy, old\"\nSAW,12,\n",
    ];

    protected function setUp(): void
    {
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $drafts->install($drafts->write(self::OWNER, 'acme/tools', self::FILES));
        $this->signInWith(Permissions::ADMINISTER, 'record.tool.read');
        // The snapshot as the database gives it back.
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    public function testARenameAndAnArchivedFieldFollowIntoTheSeed(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->renameField('tool', 'code', 'sku');
        $metadata->archiveField('tool', 'note');

        $exported = $this->export();

        self::assertSame(['objects/tool.yaml', 'package.yaml', 'seeds/tool.yaml', 'seeds/tools.csv'], array_keys($exported->draft->files));
        self::assertSame("sku,cost\nHAM,10\nSAW,12\n", $exported->draft->files['seeds/tools.csv']);
        self::assertStringContainsString('key: sku', $exported->draft->files['seeds/tool.yaml']);
        self::assertStringContainsString('mode: managed', $exported->draft->files['seeds/tool.yaml']);
        self::assertSame(['objects/tool.yaml: change field acme.tool.code', 'objects/tool.yaml: remove field acme.tool.note'], array_map(strval(...), $exported->changedHere));
        self::assertSame([], self::getContainer()->get(PackageDrafts::class)->problems($exported->draft));

        // A rename, a removal: a major version, which finds nothing left to change.
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $draft = $drafts->write(self::OWNER, 'acme/tools', ['package.yaml' => str_replace('1.0.0', '2.0.0', $exported->draft->files['package.yaml'])]);
        $preview = $drafts->previewUpgrade($draft);
        self::assertSame([[], [], []], [array_map(strval(...), $preview->changes), $preview->conflicts, array_map(strval(...), $preview->refusals)]);
    }

    public function testARestrictedFieldOfItsRecordsNeedsItsPermission(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('tool', 'cost', FieldRestriction::Read);

        $drafts = self::getContainer()->get(PackageDrafts::class);
        $draft = $drafts->write(self::OWNER, 'acme/tools', ['package.yaml' => str_replace('1.0.0', '1.0.1', self::FILES['package.yaml'])]);
        self::assertStringContainsString('with their "cost", which you may not read', implode(' ', $drafts->previewUpgrade($draft)->refusals));

        $this->expectException(DraftRefused::class);
        $this->expectExceptionMessage('with their "cost", which you may not read');
        $this->export();
    }

    private function export(): ExportedDraft
    {
        return self::getContainer()->get(InstalledPackageDrafts::class)->export(self::OWNER, 'acme/tools', true);
    }

    private function signInWith(string ...$permissions): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser(self::OWNER, 'correct horse battery staple', 'Ada', 'Lovelace');
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($permissions as $permission) {
            $container->get(RbacManagerInterface::class)->assign(self::OWNER, $permission);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier(self::OWNER);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
