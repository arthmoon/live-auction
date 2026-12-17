<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaValidator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The price of keeping Doctrine attributes out of the domain is that the
 * mapping lives in a separate file, which can drift from the class it maps
 * without anyone noticing until a query returns nonsense.
 *
 * This is the thing that notices.
 */
final class MappingIsConsistentTest extends KernelTestCase
{
    public function testEveryMappingMatchesTheClassItMaps(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $errors = (new SchemaValidator($em))->validateMapping();

        self::assertSame([], $errors, $this->describe($errors));
    }

    /**
     * @param array<string, list<string>> $errors
     */
    private function describe(array $errors): string
    {
        $lines = [];

        foreach ($errors as $class => $messages) {
            foreach ($messages as $message) {
                $lines[] = $class . ': ' . $message;
            }
        }

        return implode("\n", $lines);
    }
}
