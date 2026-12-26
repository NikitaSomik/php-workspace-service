<?php

declare(strict_types=1);

use App\Auth\Contract\UserRegistered;
use App\Billing\Payment\PaymentProvider;
use App\Tests\Support\AuditLogFailureToggle;
use App\Tests\Support\ConcurrentTokenExchange;
use App\Tests\Support\FailAuditLogEventSubscriber;
use App\Tests\Support\FailFlushListener;
use App\Tests\Support\FailOnUserRegistered;
use App\Tests\Support\FlushCounter;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\MailFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\PaymentProviderStub;
use App\Tests\Support\PwnedPasswordsStub;
use App\Tests\Support\RivalRequest;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\Event\MessageEvent;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $di): void {
    $di->services()
        ->set(AuditLogFailureToggle::class)
        ->set(FailAuditLogEventSubscriber::class)
        ->args([service(AuditLogFailureToggle::class)])
        ->tag('kernel.event_subscriber')
        ->set(FlushFailureToggle::class)
        ->set(FailFlushListener::class)
        ->args([service(FlushFailureToggle::class), service('doctrine.dbal.default_connection')])
        ->tag('doctrine.event_listener', ['event' => 'onFlush'])
        ->set(FlushCounter::class)
        ->tag('doctrine.event_listener', ['event' => 'onFlush'])
        // Above Mailer's MessageLoggerListener (-255), so that a failed send is not counted as sent.
        ->set(MailFailureToggle::class)
        ->tag('kernel.event_listener', ['event' => MessageEvent::class, 'method' => 'onMessage', 'priority' => 0])
        ->set(OutboxRelay::class)
        ->args([service('messenger.transport.async.outbox'), service('event.bus')])
        ->public()
        ->set(ConcurrentTokenExchange::class)
        ->args([service('doctrine.dbal.default_connection')])
        ->tag('doctrine.event_listener', ['event' => 'postLoad'])
        ->set(RivalRequest::class)
        ->args([service('doctrine.dbal.default_connection')])
        ->tag('doctrine.event_listener', ['event' => 'postLoad'])
        ->tag('doctrine.event_listener', ['event' => 'prePersist'])
        ->tag('doctrine.event_listener', ['event' => 'preRemove'])
        ->set(FailOnUserRegistered::class)
        ->tag('kernel.event_listener', ['event' => UserRegistered::class])
        ->set(PwnedPasswordsStub::class)
        ->set(PaymentProviderStub::class)
        ->alias(PaymentProvider::class, PaymentProviderStub::class)->public();
};
