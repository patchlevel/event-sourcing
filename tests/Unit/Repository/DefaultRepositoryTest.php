<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Repository;

use DateTimeImmutable;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Message\StreamClosed;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadata;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\Snapshot;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventMetadataFactory;
use Patchlevel\EventSourcing\Repository\AggregateAlreadyExists;
use Patchlevel\EventSourcing\Repository\AggregateDetached;
use Patchlevel\EventSourcing\Repository\AggregateNotFound;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Repository\AggregateUnknown;
use Patchlevel\EventSourcing\Repository\DefaultRepository;
use Patchlevel\EventSourcing\Repository\InvalidAggregate;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamDecorator;
use Patchlevel\EventSourcing\Repository\PlayheadMismatch;
use Patchlevel\EventSourcing\Repository\WrongAggregate;
use Patchlevel\EventSourcing\Snapshot\SnapshotNotFound;
use Patchlevel\EventSourcing\Snapshot\SnapshotStore;
use Patchlevel\EventSourcing\Snapshot\SnapshotVersionInvalid;
use Patchlevel\EventSourcing\Store\ArchivedHeader;
use Patchlevel\EventSourcing\Store\Criteria\ArchivedCriterion;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\FromPlayheadCriterion;
use Patchlevel\EventSourcing\Store\Criteria\StreamCriterion;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\UniqueConstraintViolation;
use Patchlevel\EventSourcing\Tests\ReturnCallback;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\AutoInitializableProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\BrokenAutoInitializableProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\NameChanged;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithBrokenPlayhead;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithSnapshot;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

#[CoversClass(DefaultRepository::class)]
final class DefaultRepositoryTest extends TestCase
{
    public function testSaveAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->atLeastOnce())
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                return $message->header(PlayheadHeader::class)->playhead === 1;
            });

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);
        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $aggregate->visitProfile(ProfileId::fromString('2'));

        $repository->save($aggregate);

        self::assertContains(['debug', 'Repository: Aggregate "profile" with the id "1" saved.'], $logger->records);
    }

    public function testUpdateAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                if ($message->header(PlayheadHeader::class)->playhead === 1 && $message->event()::class === ProfileCreated::class) {
                    return true;
                }

                return $message->header(PlayheadHeader::class)->playhead === 2 && $message->event()::class === ProfileVisited::class;
            });

        $repository = new DefaultRepository($store, Profile::metadata());
        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $repository->save($aggregate);

        $aggregate->visitProfile(ProfileId::fromString('2'));
        $repository->save($aggregate);
    }

    public function testEventBus(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects($this->exactly(2))->method('save');

        $eventBus = $this->createMock(EventBus::class);
        $eventBus
            ->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                if ($message->header(PlayheadHeader::class)->playhead === 1 && $message->event()::class === ProfileCreated::class) {
                    return true;
                }

                return $message->header(PlayheadHeader::class)->playhead === 2 && $message->event()::class === ProfileVisited::class;
            });

        $repository = new DefaultRepository($store, Profile::metadata(), $eventBus);
        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $repository->save($aggregate);

        $aggregate->visitProfile(ProfileId::fromString('2'));
        $repository->save($aggregate);
    }

    public function testDecorator(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->atLeastOnce())
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                if (!$message->hasHeader(ArchivedHeader::class)) {
                    return false;
                }

                return $message->header(PlayheadHeader::class)->playhead === 1;
            });

        $decorator = new class implements MessageDecorator {
            public function __invoke(Message $message): Message
            {
                return $message->withHeader(new ArchivedHeader());
            }
        };

        $repository = new DefaultRepository(
            $store,
            Profile::metadata(),
            null,
            null,
            $decorator,
        );

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $repository->save($aggregate);
    }

    public function testSaveWrongAggregate(): void
    {
        $store = $this->createMock(Store::class);

        $repository = new DefaultRepository(
            $store,
            Profile::metadata(),
        );

        $aggregate = ProfileWithSnapshot::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $this->expectException(WrongAggregate::class);

        $repository->save($aggregate);
    }

    public function testSaveAggregateWithEmptyEventStream(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                return $message->header(PlayheadHeader::class)->playhead === 1;
            });

        $repository = new DefaultRepository($store, Profile::metadata());
        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $repository->save($aggregate);
        $repository->save($aggregate);
    }

    public function testDetachedException(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->atLeastOnce())
            ->method('save')
            ->with($this->isInstanceOf(Message::class))
            ->willThrowException(new RuntimeException());

        $repository = new DefaultRepository($store, Profile::metadata());

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        try {
            $repository->save($aggregate);
        } catch (Throwable) {
            // do nothing
        }

        $this->expectException(AggregateDetached::class);
        $repository->save($aggregate);
    }

    public function testUnknownException(): void
    {
        $this->expectException(AggregateUnknown::class);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->never())
            ->method('save')
            ->with($this->isInstanceOf(Message::class));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $aggregate->releaseEvents();
        $aggregate->visitProfile(ProfileId::fromString('2'));

        try {
            $repository->save($aggregate);
        } finally {
            self::assertContains(
                ['error', 'Repository: Aggregate "profile" with the id "1" is unknown.'],
                $logger->records,
            );
        }
    }

    public function testDuplicate(): void
    {
        $this->expectException(AggregateAlreadyExists::class);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Message::class))
            ->willThrowException(new UniqueConstraintViolation());

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        try {
            $repository->save($aggregate);
        } finally {
            self::assertContains(
                ['error', 'Repository: Aggregate "' . Profile::class . '" with the id "1" already exists.'],
                $logger->records,
            );
        }
    }

    public function testDuplicateKeepsThePreviousException(): void
    {
        $previous = new UniqueConstraintViolation();

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Message::class))
            ->willThrowException($previous);

        $repository = new DefaultRepository($store, Profile::metadata());

        try {
            $repository->save(Profile::createProfile(
                ProfileId::fromString('1'),
                Email::fromString('hallo@patchlevel.de'),
            ));
            self::fail('Expected AggregateAlreadyExists to be thrown');
        } catch (AggregateAlreadyExists $e) {
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testOutdatedKeepsThePreviousException(): void
    {
        $previous = new UniqueConstraintViolation();

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('save')
            ->with($this->isInstanceOf(Message::class))
            ->willReturnOnConsecutiveCalls(
                true,
                $this->throwException($previous),
            );

        $repository = new DefaultRepository($store, Profile::metadata());

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $repository->save($aggregate);

        $aggregate->visitProfile(ProfileId::fromString('2'));

        try {
            $repository->save($aggregate);
            self::fail('Expected AggregateOutdated to be thrown');
        } catch (AggregateOutdated $e) {
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testOutdated(): void
    {
        $this->expectException(AggregateOutdated::class);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('save')
            ->willReturnOnConsecutiveCalls(
                true,
                $this->throwException(new UniqueConstraintViolation()),
            );

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $repository->save($aggregate);

        $aggregate->visitProfile(ProfileId::fromString('2'));

        try {
            $repository->save($aggregate);
        } finally {
            self::assertContains(
                ['error', 'Repository: Aggregate "' . Profile::class . '" with the id "1" is outdated.'],
                $logger->records,
            );
        }
    }

    public function testSaveAggregateWithSplitStream(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->atLeastOnce())
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'profile-1') {
                    return false;
                }

                return $message->header(PlayheadHeader::class)->playhead === 1;
            });

        $store->expects($this->once())->method('transactional')->willReturnCallback(static function (callable $callback): void {
            $callback();
        });

        $repository = new DefaultRepository(
            $store,
            Profile::metadata(),
            null,
            null,
            new SplitStreamDecorator(new AttributeEventMetadataFactory()),
        );

        $aggregate = Profile::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );
        $aggregate->visitProfile(ProfileId::fromString('2'));
        $aggregate->splitIt();

        $repository->save($aggregate);
    }

    public function testLoadAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
                new ArchivedCriterion(false),
            ))->willReturn(new Stream([
                Message::create(
                    new ProfileCreated(
                        ProfileId::fromString('1'),
                        Email::fromString('hallo@patchlevel.de'),
                    ),
                )
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(Profile::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
        self::assertContains(
            ['debug', 'Repository: Aggregate "profile" with the id "1" loaded from store.'],
            $logger->records,
        );
    }

    public function testLoadAggregateTwice(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
                new ArchivedCriterion(false),
            ))->willReturn(
                new Stream([
                    Message::create(
                        new ProfileCreated(
                            ProfileId::fromString('1'),
                            Email::fromString('hallo@patchlevel.de'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile-1'))
                        ->withHeader(new PlayheadHeader(1))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                ]),
                new Stream([
                    Message::create(
                        new ProfileCreated(
                            ProfileId::fromString('1'),
                            Email::fromString('hallo@patchlevel.de'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile-1'))
                        ->withHeader(new PlayheadHeader(1))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                ]),
            );

        $repository = new DefaultRepository($store, Profile::metadata());

        $aggregate1 = $repository->load(ProfileId::fromString('1'));
        $aggregate2 = $repository->load(ProfileId::fromString('1'));

        self::assertEquals($aggregate1, $aggregate2);
        self::assertNotSame($aggregate1, $aggregate2);
    }

    public function testAggregateNotFound(): void
    {
        $this->expectException(AggregateNotFound::class);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream());

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, Profile::metadata(), logger: $logger);

        try {
            $repository->load(ProfileId::fromString('1'));
        } finally {
            self::assertContains(
                ['debug', 'Repository: Aggregate "profile" with the id "1" not found.'],
                $logger->records,
            );
        }
    }

    public function testHasAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('count')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
            ))
            ->willReturn(1);

        $repository = new DefaultRepository($store, Profile::metadata());

        self::assertTrue($repository->has(ProfileId::fromString('1')));
    }

    public function testNotHasAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('count')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
            ))
            ->willReturn(0);

        $repository = new DefaultRepository($store, Profile::metadata());

        self::assertFalse($repository->has(ProfileId::fromString('1')));
    }

    public function testLoadAggregateWithSnapshot(): void
    {
        $id = ProfileId::fromString('1');

        $profile = ProfileWithSnapshot::createProfile(
            $id,
            Email::fromString('hallo@patchlevel.de'),
        );

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new FromPlayheadCriterion(1),
            ))
            ->willReturn(new Stream());
        $store
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Message::class));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore->method('load')->with(ProfileWithSnapshot::class, $id)->willReturn($profile);

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
            logger: $logger,
        );

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
        self::assertContains(
            ['debug', 'Repository: Aggregate "profile_with_snapshot" with the id "1" loaded from snapshot.'],
            $logger->records,
        );

        $repository->save($aggregate);
    }

    public function testLoadAggregateWithSnapshotFirstTime(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(
                new Stream([
                    Message::create(
                        new ProfileCreated(
                            ProfileId::fromString('1'),
                            Email::fromString('hallo@patchlevel.de'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(1))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                    Message::create(
                        new ProfileVisited(
                            ProfileId::fromString('1'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(2))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                    Message::create(
                        new ProfileVisited(
                            ProfileId::fromString('1'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(3))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                ]),
            );

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(
                ProfileWithSnapshot::class,
                ProfileId::fromString('1'),
            )
            ->willThrowException(new SnapshotNotFound(
                ProfileWithSnapshot::class,
                ProfileId::fromString('1'),
            ));

        $snapshotStore
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(ProfileWithSnapshot::class));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
            logger: $logger,
        );

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(3, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
        self::assertContains(
            ['debug', 'Repository: Snapshot for aggregate "profile_with_snapshot" with the id "1" not found.'],
            $logger->records,
        );
        self::assertContains(
            ['debug', 'Repository: Save snapshot for aggregate "' . ProfileWithSnapshot::class . '" with the id "1".'],
            $logger->records,
        );
    }

    public function testLoadAggregateWithSnapshotAndSaveNewVersion(): void
    {
        $profile = ProfileWithSnapshot::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new FromPlayheadCriterion(1),
            ))
            ->willReturn(new Stream([
                Message::create(
                    new ProfileVisited(
                        ProfileId::fromString('1'),
                    ),
                )
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                Message::create(
                    new ProfileVisited(
                        ProfileId::fromString('1'),
                    ),
                )
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(2))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                Message::create(
                    new ProfileVisited(
                        ProfileId::fromString('1'),
                    ),
                )
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(3))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));
        $store
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Message::class));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, ProfileId::fromString('1'))
            ->willReturn($profile);

        $snapshotStore
            ->expects($this->once())
            ->method('save')
            ->with($profile);

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
        );

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(4, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());

        $repository->save($aggregate);
    }

    public function testLoadAggregateWithoutSnapshot(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream([
                Message::create(
                    new ProfileCreated(
                        ProfileId::fromString('1'),
                        Email::fromString('hallo@patchlevel.de'),
                    ),
                )
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, ProfileId::fromString('1'))
            ->willThrowException(new SnapshotNotFound(ProfileWithSnapshot::class, ProfileId::fromString('1')));

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
        );

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
    }

    public function testSaveAggregateInOtherStream(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('save')
            ->willReturnCallback(static function (Message $message) {
                if ($message->header(StreamNameHeader::class)->streamName !== 'other-1') {
                    return false;
                }

                return $message->header(PlayheadHeader::class)->playhead === 1;
            });

        $repository = new DefaultRepository($store, ProfileWithStream::metadata());
        $aggregate = ProfileWithStream::createProfile(
            ProfileId::fromString('1'),
            Email::fromString('hallo@patchlevel.de'),
        );

        $aggregate->visitProfile(ProfileId::fromString('2'));
        $repository->save($aggregate);
    }

    public function testLoadAggregateFromOtherStream(): void
    {
        $store = $this->createMock(Store::class);

        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('other-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream([
                Message::create(
                    new ProfileCreated(
                        ProfileId::fromString('1'),
                        Email::fromString('hallo@patchlevel.de'),
                    ),
                )->withHeader(new StreamNameHeader('other-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $repository = new DefaultRepository($store, ProfileWithStream::metadata());
        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithStream::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
    }

    public function testLoadInitializableAggregate(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->willReturn(new Stream([]));
        $store
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Message::class));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, AutoInitializableProfile::metadata(), logger: $logger);
        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(AutoInitializableProfile::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertContains(
            ['debug', 'Repository: Auto initialize aggregate "auto_initializable_profile" with the id "1".'],
            $logger->records,
        );

        $repository->save($aggregate);
    }

    public function testLoadInitializableAggregateWithInvalidReturn(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->willReturn(new Stream([]));

        $repository = new DefaultRepository($store, BrokenAutoInitializableProfile::metadata());

        $this->expectException(InvalidAggregate::class);

        $repository->load(ProfileId::fromString('1'));
    }

    public function testLoadAggregateWithSnapshotRebuildFailed(): void
    {
        $id = ProfileId::fromString('1');

        $profile = ProfileWithSnapshot::createProfile(
            $id,
            Email::fromString('hallo@patchlevel.de'),
        );

        $badMessage = Message::create(new NameChanged('foo'))
            ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
            ->withHeader(new PlayheadHeader(2))
            ->withHeader(new RecordedOnHeader(new DateTimeImmutable()));

        $goodMessage = Message::create(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('hallo@patchlevel.de'),
            ),
        )
            ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
            ->withHeader(new PlayheadHeader(1))
            ->withHeader(new RecordedOnHeader(new DateTimeImmutable()));

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('load')
            ->willReturnCallback(new ReturnCallback([
                [
                    [
                        new Criteria(
                            new StreamCriterion('profile_with_snapshot-1'),
                            new FromPlayheadCriterion(1),
                        ),
                        null,
                        null,
                        false,
                    ],
                    new Stream([$badMessage]),
                ],
                [
                    [
                        new Criteria(
                            new StreamCriterion('profile_with_snapshot-1'),
                            new ArchivedCriterion(false),
                        ),
                        null,
                        null,
                        false,
                    ],
                    new Stream([$goodMessage]),
                ],
            ]));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, $id)
            ->willReturn($profile);
        $snapshotStore
            ->expects($this->never())
            ->method('save');

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
            logger: $logger,
        );

        $aggregate = $repository->load($id);

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
        self::assertEquals(Email::fromString('hallo@patchlevel.de'), $aggregate->email());
        self::assertContains(
            ['error', 'Repository: Aggregate "profile_with_snapshot" with the id "1" could not be rebuild from snapshot.'],
            $logger->records,
        );
        self::assertContains(
            ['error', 'Rebuild from snapshot of aggregate "' . ProfileWithSnapshot::class . '" with the id "1" failed'],
            $logger->records,
        );
    }

    public function testLoadAggregateWithSnapshotVersionInvalid(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(
                new Stream([
                    Message::create(
                        new ProfileCreated(
                            ProfileId::fromString('1'),
                            Email::fromString('hallo@patchlevel.de'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(1))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                    Message::create(
                        new ProfileVisited(
                            ProfileId::fromString('1'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(2))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                    Message::create(
                        new ProfileVisited(
                            ProfileId::fromString('1'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                        ->withHeader(new PlayheadHeader(3))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                ]),
            );

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(
                ProfileWithSnapshot::class,
                ProfileId::fromString('1'),
            )
            ->willThrowException(new SnapshotVersionInvalid('profile_with_snapshot-1'));

        $snapshotStore
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(ProfileWithSnapshot::class));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
            logger: $logger,
        );

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithSnapshot::class, $aggregate);
        self::assertSame(3, $aggregate->playhead());
        self::assertEquals(ProfileId::fromString('1'), $aggregate->id());
        self::assertContains(
            ['debug', 'Repository: Snapshot for aggregate "profile_with_snapshot" with the id "1" is invalid.'],
            $logger->records,
        );
    }

    public function testSavePlayheadMismatch(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->willReturn(
                new Stream([
                    Message::create(
                        new ProfileCreated(
                            ProfileId::fromString('1'),
                            Email::fromString('hallo@patchlevel.de'),
                        ),
                    )
                        ->withHeader(new StreamNameHeader('profile_with_broken_playhead-1'))
                        ->withHeader(new PlayheadHeader(1))
                        ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                ]),
            );
        $store
            ->expects($this->never())
            ->method('save');

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $repository = new DefaultRepository($store, ProfileWithBrokenPlayhead::metadata(), logger: $logger);

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(ProfileWithBrokenPlayhead::class, $aggregate);

        $aggregate->visit();

        $this->expectException(PlayheadMismatch::class);

        try {
            $repository->save($aggregate);
        } finally {
            self::assertContains(
                ['error', 'Repository: Aggregate "profile_with_broken_playhead" with the id "1" has a playhead mismatch. Expected "0" but got "1".'],
                $logger->records,
            );
        }
    }

    public function testLoadAggregateIgnoresSnapshotStoreWithoutSnapshotMetadata(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream([
                Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de')))
                    ->withHeader(new StreamNameHeader('profile-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore->expects($this->never())->method('load');
        $snapshotStore->expects($this->never())->method('save');

        $repository = new DefaultRepository($store, Profile::metadata(), null, $snapshotStore);

        $aggregate = $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(Profile::class, $aggregate);
        self::assertSame(1, $aggregate->playhead());
    }

    public function testLoadAggregateClosesStream(): void
    {
        $stream = new Stream([
            Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de')))
                ->withHeader(new StreamNameHeader('profile-1'))
                ->withHeader(new PlayheadHeader(1))
                ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
        ]);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn($stream);

        $repository = new DefaultRepository($store, Profile::metadata());
        $repository->load(ProfileId::fromString('1'));

        $this->expectException(StreamClosed::class);

        $stream->current();
    }

    public function testLoadAggregateWithSnapshotClosesStream(): void
    {
        $id = ProfileId::fromString('1');

        $profile = ProfileWithSnapshot::createProfile(
            $id,
            Email::fromString('hallo@patchlevel.de'),
        );

        $stream = new Stream([
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                ->withHeader(new PlayheadHeader(2))
                ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
        ]);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new FromPlayheadCriterion(1),
            ))
            ->willReturn($stream);

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, $id)
            ->willReturn($profile);
        $snapshotStore
            ->expects($this->never())
            ->method('save');

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
        );

        $aggregate = $repository->load($id);

        self::assertSame($profile, $aggregate);
        self::assertSame(2, $aggregate->playhead());

        $this->expectException(StreamClosed::class);

        $stream->current();
    }

    public function testLoadAggregateSavesSnapshotWhenBatchSizeIsReached(): void
    {
        $id = ProfileId::fromString('1');

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream([
                Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de')))
                    ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
                Message::create(new ProfileVisited(ProfileId::fromString('1')))
                    ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                    ->withHeader(new PlayheadHeader(2))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, $id)
            ->willThrowException(new SnapshotNotFound(ProfileWithSnapshot::class, $id));
        $snapshotStore
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(ProfileWithSnapshot::class));

        $repository = new DefaultRepository(
            $store,
            ProfileWithSnapshot::metadata(),
            null,
            $snapshotStore,
        );

        $aggregate = $repository->load($id);

        self::assertSame(2, $aggregate->playhead());
    }

    public function testLoadAggregateSavesSnapshotWithoutBatchSize(): void
    {
        $id = ProfileId::fromString('1');
        $metadata = ProfileWithSnapshot::metadata();

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(
                new StreamCriterion('profile_with_snapshot-1'),
                new ArchivedCriterion(false),
            ))
            ->willReturn(new Stream([
                Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de')))
                    ->withHeader(new StreamNameHeader('profile_with_snapshot-1'))
                    ->withHeader(new PlayheadHeader(1))
                    ->withHeader(new RecordedOnHeader(new DateTimeImmutable())),
            ]));

        $snapshotStore = $this->createMock(SnapshotStore::class);
        $snapshotStore
            ->expects($this->once())
            ->method('load')
            ->with(ProfileWithSnapshot::class, $id)
            ->willThrowException(new SnapshotNotFound(ProfileWithSnapshot::class, $id));
        $snapshotStore
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(ProfileWithSnapshot::class));

        $repository = new DefaultRepository(
            $store,
            new AggregateRootMetadata(
                $metadata->className,
                $metadata->name,
                $metadata->idProperty,
                $metadata->applyMethods,
                $metadata->suppressEvents,
                $metadata->suppressAll,
                new Snapshot('memory'),
            ),
            null,
            $snapshotStore,
        );

        $aggregate = $repository->load($id);

        self::assertSame(1, $aggregate->playhead());
    }
}
