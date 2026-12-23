<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use ArrayObject;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadata;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\OpenTelemetry\TraceParent;
use Patchlevel\EventSourcing\OpenTelemetry\TracingMiddleware;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\IndexHeader;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCallType;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(TracingMiddleware::class)]
final class TracingMiddlewareTest extends TestCase
{
    public function testAProcessorContinuesTheTraceOfTheEvent(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'))
            ->withHeader(new EventIdHeader('e1'))
            ->withHeader(new CorrelationHeader('k'))
            ->withHeader(new CausationHeader('c1', CauseType::Command))
            ->withHeader(new IndexHeader(42))
            ->withHeader(new StreamNameHeader('profile-1'))
            ->withHeader(new PlayheadHeader(3));

        $active = null;

        // the span of the process that recorded the event is still active if the subscriber runs in the same process
        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $middleware->handle(
                new SubscriberCall(
                    $message,
                    new Subscription('mailer', 'processor', RunMode::FromBeginning, Status::Active, 41, null, 2),
                    new SubscriberMetadata('mailer'),
                ),
                static function () use (&$active): void {
                    $active = Span::getCurrent();
                },
            );
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);

        $span = $provider->spans[1];

        self::assertSame($span, $active);
        self::assertSame('mailer process ProfileVisited', $span->name);
        self::assertSame(SpanKind::KIND_CONSUMER, $span->kind);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $span->getContext()->getTraceId());
        self::assertSame('b7ad6b7169203331', $span->parent?->getSpanId());
        self::assertTrue($span->parent->isRemote());
        self::assertSame([], $span->links);
        self::assertSame(
            [
                'messaging.operation.type' => 'process',
                'patchlevel.subscription.id' => 'mailer',
                'patchlevel.subscription.group' => 'processor',
                'patchlevel.subscription.attempt' => 2,
                'patchlevel.event.class' => ProfileVisited::class,
                'messaging.message.id' => 'e1',
                'patchlevel.correlation_id' => 'k',
                'patchlevel.causation_id' => 'c1',
                'patchlevel.event.index' => 42,
                'patchlevel.event.stream' => 'profile-1',
                'patchlevel.event.playhead' => 3,
            ],
            $span->attributes,
        );
        self::assertTrue($span->ended);
        self::assertSame(['test', 'patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testEverythingElseStartsANewTraceThatLinksToTheTraceOfTheEvent(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'));

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $middleware->handle(
                new SubscriberCall($message, new Subscription('profile', 'projector'), new SubscriberMetadata('profile')),
                static function (): void {
                },
            );
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);

        $span = $provider->spans[1];

        self::assertNull($span->parent);
        self::assertSame('00000000000000000000000000000002', $span->getContext()->getTraceId());
        self::assertCount(1, $span->links);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $span->links[0]->getTraceId());
        self::assertSame('b7ad6b7169203331', $span->links[0]->getSpanId());
        self::assertSame(
            [
                'messaging.operation.type' => 'process',
                'patchlevel.subscription.id' => 'profile',
                'patchlevel.subscription.group' => 'projector',
                'patchlevel.subscription.attempt' => 0,
                'patchlevel.event.class' => ProfileVisited::class,
            ],
            $span->attributes,
        );
    }

    public function testAnEventWithoutATraceStartsANewTrace(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $middleware->handle(
                new SubscriberCall(
                    Message::create(new stdClass()),
                    new Subscription('mailer', 'processor'),
                    new SubscriberMetadata('mailer'),
                ),
                static function (): void {
                },
            );
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);
        self::assertSame('mailer process stdClass', $provider->spans[1]->name);
        self::assertNull($provider->spans[1]->parent);
        self::assertSame([], $provider->spans[1]->links);
    }

    public function testTheTraceStateOfTheEventIsKept(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'vendor=value'));

        $middleware->handle(
            new SubscriberCall($message, new Subscription('mailer', 'processor'), new SubscriberMetadata('mailer')),
            static function (): void {
            },
        );

        self::assertCount(1, $provider->spans);
        self::assertSame('b7ad6b7169203331', $provider->spans[0]->parent?->getSpanId());
        self::assertSame('value', $provider->spans[0]->parent->getTraceState()?->get('vendor'));
    }

    public function testAnUnsampledTraceOfTheEventStaysUnsampled(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00'));

        $middleware->handle(
            new SubscriberCall($message, new Subscription('mailer', 'processor'), new SubscriberMetadata('mailer')),
            static function (): void {
            },
        );

        self::assertCount(1, $provider->spans);
        self::assertSame('b7ad6b7169203331', $provider->spans[0]->parent?->getSpanId());
        self::assertFalse($provider->spans[0]->parent->isSampled());
    }

    public function testAnInvalidTraceOfTheEventStartsANewTrace(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('invalid'));

        $middleware->handle(
            new SubscriberCall($message, new Subscription('mailer', 'processor'), new SubscriberMetadata('mailer')),
            static function (): void {
            },
        );

        self::assertCount(1, $provider->spans);
        self::assertNull($provider->spans[0]->parent);
        self::assertSame([], $provider->spans[0]->links);
    }

    public function testTheSubscriberWinsOverItsGroupAndTheGroupOverTheDefault(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware(
            $provider,
            TraceParent::None,
            ['processor' => TraceParent::Link, 'audit' => TraceParent::Child],
            ['mailer' => TraceParent::Child, 'silent' => TraceParent::None],
        );

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'));

        /** @var ArrayObject<int, string> $called */
        $called = new ArrayObject();

        $subscriptions = [
            new Subscription('mailer', 'processor'),
            new Subscription('other', 'processor'),
            new Subscription('log', 'audit'),
            new Subscription('silent', 'audit'),
            new Subscription('profile', 'projector'),
        ];

        foreach ($subscriptions as $subscription) {
            $middleware->handle(
                new SubscriberCall($message, $subscription, new SubscriberMetadata($subscription->id())),
                static function () use ($called, $subscription): void {
                    $called[] = $subscription->id();
                },
            );
        }

        self::assertSame(['mailer', 'other', 'log', 'silent', 'profile'], $called->getArrayCopy());
        self::assertCount(3, $provider->spans);
        self::assertSame('mailer process ProfileVisited', $provider->spans[0]->name);
        self::assertSame('b7ad6b7169203331', $provider->spans[0]->parent?->getSpanId());
        self::assertSame('other process ProfileVisited', $provider->spans[1]->name);
        self::assertNull($provider->spans[1]->parent);
        self::assertCount(1, $provider->spans[1]->links);
        self::assertSame('log process ProfileVisited', $provider->spans[2]->name);
        self::assertSame('b7ad6b7169203331', $provider->spans[2]->parent?->getSpanId());
    }

    public function testThePartitionsOfASubscriberShareItsSetting(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider, TraceParent::Link, [], ['mailer' => TraceParent::None]);

        $called = 0;

        $middleware->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                Subscription::partition(new Subscription('mailer'), 'tenant', 0),
                new SubscriberMetadata('mailer'),
            ),
            static function () use (&$called): void {
                $called++;
            },
        );

        self::assertSame(1, $called);
        self::assertSame([], $provider->spans);
    }

    public function testABootingSubscriptionGetsNoSpans(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $called = 0;

        $middleware->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('mailer', 'processor', RunMode::FromBeginning, Status::Booting),
                new SubscriberMetadata('mailer'),
            ),
            static function () use (&$called): void {
                $called++;
            },
        );

        self::assertSame(1, $called);
        self::assertSame([], $provider->spans);
        self::assertSame([], $provider->tracers);
    }

    public function testTheFailedMethodGetsItsOwnSpanName(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);

        $middleware->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('mailer', 'processor'),
                new SubscriberMetadata('mailer'),
                SubscriberCallType::Failed,
                new RuntimeException('error'),
            ),
            static function (): void {
            },
        );

        self::assertCount(1, $provider->spans);
        self::assertSame('mailer failed ProfileVisited', $provider->spans[0]->name);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $middleware = new TracingMiddleware($provider);
        $error = new RuntimeException('error');

        try {
            $middleware->handle(
                new SubscriberCall(
                    Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                    new Subscription('mailer', 'processor'),
                    new SubscriberMetadata('mailer'),
                ),
                static function () use ($provider, $error): void {
                    if ($provider->enabled) {
                        throw $error;
                    }
                },
            );
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertSame([$error], $provider->spans[0]->exceptions);
        self::assertTrue($provider->spans[0]->ended);
    }

    public function testNoSpanIfTheTracerIsDisabled(): void
    {
        $provider = new RecordingTracerProvider(false);
        $middleware = new TracingMiddleware($provider);

        $called = 0;

        $middleware->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('mailer', 'processor'),
                new SubscriberMetadata('mailer'),
            ),
            static function () use (&$called): void {
                $called++;
            },
        );

        self::assertSame(1, $called);
        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $called = 0;

        (new TracingMiddleware())->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('mailer', 'processor'),
                new SubscriberMetadata('mailer'),
            ),
            static function () use (&$called): void {
                $called++;
            },
        );

        self::assertSame(1, $called);
    }
}
