<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Metadata;

use App\Module\Metadata\Contract\Dto\ObjectGroup\ObjectGroupDto;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\ObjectGroupsInterface;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The groups of objects: named sets by label, an object in any number of them by id.
 */
final class ObjectGroupsTest extends KernelTestCase
{
    private string $product;

    private string $category;

    protected function setUp(): void
    {
        $manager = $this->manager();
        $this->product = $manager->createObject('product', 'Product', 'Products');
        $this->category = $manager->createObject('category', 'Category', 'Categories');
    }

    public function testListsTheGroupsByLabel(): void
    {
        $groups = $this->objectGroups();
        $shop = $groups->createGroup('shop', 'Shop');
        $groups->createGroup('catalogue', 'Catalogue');
        $groups->createGroup('office', 'office');

        $groups->relabelGroup($shop, '  Store ');

        self::assertSame([['catalogue', 'Catalogue'], ['office', 'office'], ['shop', 'Store']], self::names($groups->groups()));
        $groups->deleteGroup($shop);
        self::assertSame([['catalogue', 'Catalogue'], ['office', 'office']], self::names($groups->groups()));
    }

    public function testRefusesAMalformedOrTakenNameAndAnEmptyLabel(): void
    {
        $this->objectGroups()->createGroup('shop', 'Shop');

        self::assertSame(['name' => ['Lowercase letters and digits, words joined by underscores, 50 characters at most.'], 'label' => ['A label of 1 to 100 characters.']], $this->inputErrors(fn () => $this->objectGroups()->createGroup('Shop items', ' ')));
        self::assertSame(['name' => ['Another group has this name.']], $this->inputErrors(fn () => $this->objectGroups()->createGroup('shop', 'Shop')));
    }

    public function testHoldsAnObjectInManyGroupsById(): void
    {
        $groups = $this->objectGroups();
        $shop = $groups->createGroup('shop', 'Shop');
        $office = $groups->createGroup('office', 'Office');

        $groups->addObject($shop, $this->product);
        $groups->addObject($shop, $this->category);
        $groups->addObject($office, $this->product);
        $this->manager()->renameObject('product', 'article');

        self::assertEqualsCanonicalizing([$this->product, $this->category], $this->group($shop)->objectIds);
        self::assertSame([$this->product], $this->group($office)->objectIds);
        self::assertSame('Object "article" is in group "shop" already.', $this->refusal(fn () => $groups->addObject($shop, $this->product)), 'Renamed, still the same object.');
        self::assertSame('There is no object "'.$shop.'".', $this->refusal(fn () => $groups->addObject($shop, $shop)));
    }

    public function testTakesAnObjectOutAndKeepsItWhenTheGroupGoes(): void
    {
        $groups = $this->objectGroups();
        $shop = $groups->createGroup('shop', 'Shop');
        $office = $groups->createGroup('office', 'Office');
        $groups->addObject($shop, $this->product);
        $groups->addObject($office, $this->product);

        $groups->removeObject($shop, $this->product);
        self::assertSame([], $this->group($shop)->objectIds);
        self::assertSame('Object "product" is not in group "shop".', $this->refusal(fn () => $groups->removeObject($shop, $this->product)));

        $groups->deleteGroup($office);
        self::assertSame('There is no group of objects "'.$office.'".', $this->refusal(fn () => $groups->addObject($office, $this->product)));
        self::assertArrayHasKey('product', self::getContainer()->get(MetadataRegistryInterface::class)->allObjects(), 'The object outlives its groups.');
    }

    private function group(string $id): ObjectGroupDto
    {
        foreach ($this->objectGroups()->groups() as $group) {
            if ($group->id === $id) {
                return $group;
            }
        }

        self::fail('No group '.$id.'.');
    }

    private function objectGroups(): ObjectGroupsInterface
    {
        return self::getContainer()->get(ObjectGroupsInterface::class);
    }

    private function manager(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function refusal(\Closure $change): string
    {
        try {
            $change();
        } catch (MetadataException $e) {
            return self::getContainer()->get(MessageTranslator::class)->trans($e->text(), 'en');
        }

        return '';
    }

    /**
     * @param \Closure(): mixed $change
     *
     * @return array<string, list<string>>
     */
    private function inputErrors(\Closure $change): array
    {
        try {
            $change();
        } catch (MetadataInputInvalid $e) {
            $translator = self::getContainer()->get(MessageTranslator::class);

            return array_map(static fn (array $messages): array => array_map(static fn ($message): string => \is_string($message) ? $message : $translator->trans($message, 'en'), $messages), $e->errors);
        }

        return [];
    }

    /**
     * @param list<ObjectGroupDto> $groups
     *
     * @return list<array{string, string}>
     */
    private static function names(array $groups): array
    {
        return array_map(static fn (ObjectGroupDto $group): array => [$group->name, $group->label], $groups);
    }
}
