<?php

declare(strict_types=1);

namespace App\Tests\Application\Api;

use App\Kernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class OpenApiFileTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../docs/openapi.json';

    #[Test]
    public function committedFileShouldBeWhatTheCodeDescribes(): void
    {
        // As `make generate-openapi` runs it: the generator is a bundle of dev only, and debug
        // rebuilds a container cached before a describer or its configuration changed.
        $kernel = new Kernel('dev', true);
        $dump = new CommandTester(new Application($kernel)->find('nelmio:apidoc:dump'));

        try {
            $dump->execute(['--format' => 'json']);
        } finally {
            $kernel->shutdown();
        }

        $dump->assertCommandIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            $dump->getDisplay(),
            (string) file_get_contents(self::FILE),
            'docs/openapi.json is not what the code describes: run `make generate-openapi`.',
        );
    }
}
