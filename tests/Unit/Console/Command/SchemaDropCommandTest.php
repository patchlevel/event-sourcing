<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Console\Command;

use Patchlevel\EventSourcing\Console\Command\SchemaDropCommand;
use Patchlevel\EventSourcing\Schema\DryRunSchemaDirector;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(SchemaDropCommand::class)]
final class SchemaDropCommandTest extends TestCase
{
    public function testSuccessful(): void
    {
        $schemaManager = $this->createMock(SchemaDirector::class);
        $schemaManager->expects($this->atLeastOnce())->method('drop');

        $command = new SchemaDropCommand(
            $schemaManager,
        );

        $input = new ArrayInput(['--force' => true]);

        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(0, $exitCode);
        $content = $output->fetch();

        self::assertStringContainsString('[OK] schema deleted', $content);
    }

    public function testMissingForce(): void
    {
        $schemaManager = $this->createMock(SchemaDirector::class);
        $schemaManager->expects($this->never())->method('drop');

        $command = new SchemaDropCommand(
            $schemaManager,
        );

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(1, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString(
            '[ERROR] Please run the operation with --force to execute. All data will be lost!',
            $content,
        );
    }

    public function testDryRun(): void
    {
        $schemaManager = $this->createMock(DryRunSchemaDirector::class);
        $schemaManager->expects($this->once())->method('dryRunDrop')->willReturn([
            'drop table 1;',
            'drop table 2;',
            'drop table 3;',
        ]);

        $command = new SchemaDropCommand(
            $schemaManager,
        );

        $input = new ArrayInput(['--dry-run' => true]);

        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(0, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString('drop table 1;', $content);
        self::assertStringContainsString('drop table 2;', $content);
        self::assertStringContainsString('drop table 3;', $content);
    }

    public function testDryRunNotSupported(): void
    {
        $schemaManager = $this->createStub(SchemaDirector::class);

        $command = new SchemaDropCommand(
            $schemaManager,
        );

        $input = new ArrayInput(['--dry-run' => true]);

        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(1, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString('[ERROR] SchemaDirector dont support dry-run', $content);
    }
}
