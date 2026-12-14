<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\OpenTelemetry\TracingRepository;
use Patchlevel\EventSourcing\OpenTelemetry\TracingRepositoryManager;
use Patchlevel\EventSourcing\Repository\AggregateNotFound;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Repository\Repository;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(TracingRepositoryManager::class)]
#[CoversClass(TracingRepository::class)]
final class TracingRepositoryManagerTest extends TestCase
{
    public function testTheAggregateIsLoadedInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $id = ProfileId::fromString('1');
        $profile = Profile::createProfile($id, Email::fromString('hallo@patchlevel.de'));
        $profile->visitProfile(ProfileId::fromString('2'));

        $active = null;

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('load')->with($id)->willReturnCallback(
            static function () use (&$active, $profile): Profile {
                $active = Span::getCurrent();

                return $profile;
            },
        );

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $result = $manager->get(Profile::class)->load($id);
        } finally {
            $scope->detach();
        }

        self::assertSame($profile, $result);
        self::assertCount(2, $provider->spans);
        self::assertSame($provider->spans[1], $active);
        self::assertSame('aggregate profile load', $provider->spans[1]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[1]->kind);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
        self::assertSame(
            [
                'patchlevel.aggregate.name' => 'profile',
                'patchlevel.aggregate.class' => Profile::class,
                'patchlevel.aggregate.id' => '1',
                'patchlevel.aggregate.playhead' => 2,
            ],
            $provider->spans[1]->attributes,
        );
        self::assertTrue($provider->spans[1]->ended);
        self::assertSame(['test', 'patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testTheAggregateIsSavedInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $profile = Profile::createProfile(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de'));

        $active = null;

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('save')->with($profile)->willReturnCallback(
            static function () use (&$active): void {
                $active = Span::getCurrent();
            },
        );

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $manager->get(Profile::class)->save($profile);
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);
        self::assertSame($provider->spans[1], $active);
        self::assertSame('aggregate profile save', $provider->spans[1]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[1]->kind);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
        self::assertSame(
            [
                'patchlevel.aggregate.name' => 'profile',
                'patchlevel.aggregate.class' => Profile::class,
                'patchlevel.aggregate.id' => '1',
                'patchlevel.aggregate.playhead' => 1,
            ],
            $provider->spans[1]->attributes,
        );
        self::assertTrue($provider->spans[1]->ended);
    }

    public function testAnOutdatedAggregateIsAnEventAndNoError(): void
    {
        $provider = new RecordingTracerProvider();
        $id = ProfileId::fromString('1');
        $profile = Profile::createProfile($id, Email::fromString('hallo@patchlevel.de'));
        $error = new AggregateOutdated(Profile::class, $id);

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('save')->with($profile)->willThrowException($error);

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        try {
            $manager->get(Profile::class)->save($profile);
            self::fail('exception expected');
        } catch (AggregateOutdated $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(['aggregate_outdated'], $provider->spans[0]->events);
        self::assertNull($provider->spans[0]->status);
        self::assertSame([], $provider->spans[0]->exceptions);
        self::assertTrue($provider->spans[0]->ended);
    }

    public function testHasGetsNoSpan(): void
    {
        $provider = new RecordingTracerProvider();
        $id = ProfileId::fromString('1');

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('has')->with($id)->willReturn(true);

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        self::assertTrue($manager->get(Profile::class)->has($id));
        self::assertSame([], $provider->spans);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $id = ProfileId::fromString('1');
        $profile = Profile::createProfile($id, Email::fromString('hallo@patchlevel.de'));
        $notFound = new AggregateNotFound(Profile::class, $id);
        $notSaved = new AggregateNotFound(Profile::class, $id);

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('load')->with($id)->willThrowException($notFound);
        $repository->expects($this->once())->method('save')->with($profile)->willThrowException($notSaved);

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        $tracing = $manager->get(Profile::class);
        $caught = [];

        try {
            $tracing->load($id);
        } catch (AggregateNotFound $e) {
            $caught[] = $e;
        }

        try {
            $tracing->save($profile);
        } catch (Throwable $e) {
            $caught[] = $e;
        }

        self::assertSame([$notFound, $notSaved], $caught);
        self::assertCount(2, $provider->spans);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertSame([$notFound], $provider->spans[0]->exceptions);
        self::assertArrayNotHasKey('patchlevel.aggregate.playhead', $provider->spans[0]->attributes);
        self::assertTrue($provider->spans[0]->ended);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[1]->status);
        self::assertSame([$notSaved], $provider->spans[1]->exceptions);
        self::assertTrue($provider->spans[1]->ended);
    }

    public function testNoSpanIfTheTracerIsDisabled(): void
    {
        $provider = new RecordingTracerProvider(false);
        $id = ProfileId::fromString('1');
        $profile = Profile::createProfile($id, Email::fromString('hallo@patchlevel.de'));

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('load')->with($id)->willReturn($profile);
        $repository->expects($this->once())->method('save')->with($profile);

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager(
            $inner,
            new AggregateRootRegistry(['profile' => Profile::class]),
            $provider,
        );

        $tracing = $manager->get(Profile::class);

        self::assertSame($profile, $tracing->load($id));
        $tracing->save($profile);

        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $id = ProfileId::fromString('1');
        $profile = Profile::createProfile($id, Email::fromString('hallo@patchlevel.de'));

        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('load')->with($id)->willReturn($profile);

        $inner = $this->createMock(RepositoryManager::class);
        $inner->expects($this->once())->method('get')->with(Profile::class)->willReturn($repository);

        $manager = new TracingRepositoryManager($inner, new AggregateRootRegistry(['profile' => Profile::class]));

        self::assertSame($profile, $manager->get(Profile::class)->load($id));
    }
}
