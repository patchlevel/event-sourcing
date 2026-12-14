<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Console\Command;

use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Console\Command\DebugCommand;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Metadata\Event\EventRegistry;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function substr_count;

#[CoversClass(DebugCommand::class)]
final class DebugCommandTest extends TestCase
{
    public function testSuccessful(): void
    {
        $command = new DebugCommand(
            new AggregateRootRegistry(['profile' => Profile::class]),
            new EventRegistry(['profile.created' => ProfileCreated::class]),
        );

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(0, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString('profile', $content);
        self::assertStringContainsString(Profile::class, $content);
        self::assertStringContainsString('profile.created', $content);
        self::assertStringContainsString(ProfileCreated::class, $content);
    }

    public function testSuccessfulWithSubscribers(): void
    {
        $subscriber1 = new #[Subscriber('profile.test', RunMode::FromBeginning)]
        class {
        };

        $subscriber2 = new #[Projector('profile.projection')]
        class {
            #[Subscribe(ProfileCreated::class)]
            public function onProfileCreated(ProfileCreated $event): void
            {
            }
        };

        $command = new DebugCommand(
            new AggregateRootRegistry(['profile' => Profile::class]),
            new EventRegistry(['profile.created' => ProfileCreated::class]),
            new MetadataSubscriberAccessorRepository([$subscriber1, $subscriber2]),
        );

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(0, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString('Subscribers', $content);
        self::assertStringContainsString('id', $content);
        self::assertStringContainsString('group', $content);
        self::assertStringContainsString('run mode', $content);
        self::assertStringContainsString('events handled', $content);

        self::assertStringContainsString('profile.test', $content);
        self::assertStringContainsString('default', $content);
        self::assertStringContainsString('from_beginning', $content);

        self::assertStringContainsString('profile.projection', $content);
        self::assertStringContainsString('projector', $content);
        self::assertStringContainsString('from_beginning', $content);
        self::assertStringContainsString('profile.created', $content);
    }

    public function testShowAggregatesAndEvents(): void
    {
        $command = new DebugCommand(
            new AggregateRootRegistry(['foo_aggregate' => Profile::class]),
            new EventRegistry(['bar_event' => ProfileCreated::class]),
        );

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        self::assertSame(0, $exitCode);

        $content = $output->fetch();

        self::assertStringContainsString('Aggregates', $content);
        self::assertStringContainsString('Events', $content);
        self::assertSame(2, substr_count($content, ' name '));
        self::assertSame(2, substr_count($content, ' class '));
        self::assertStringContainsString('foo_aggregate', $content);
        self::assertStringContainsString(Profile::class, $content);
        self::assertStringContainsString('bar_event', $content);
        self::assertStringContainsString(ProfileCreated::class, $content);
    }
}
