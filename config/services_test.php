<?php

declare(strict_types=1);

use App\Auth\Contract\UserRegistered;
use App\Billing\Payment\PaymentProvider;
use App\Tests\Support\AccessSignalExchange;
use App\Tests\Support\AuditLogFailureToggle;
use App\Tests\Support\ConcurrentTokenExchange;
use App\Tests\Support\FailAuditLogEventSubscriber;
use App\Tests\Support\FailFlushListener;
use App\Tests\Support\FailOnUserRegistered;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\PaymentProviderStub;
use App\Tests\Support\PwnedPasswordsStub;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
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
        ->set(OutboxRelay::class)
        ->args([service('messenger.transport.async.outbox'), service('event.bus')])
        ->public()
        ->set(AccessSignalExchange::class)
        ->args([service('messenger.transport.access_signals')])
        ->public()
        ->set(ConcurrentTokenExchange::class)
        ->args([service('doctrine.dbal.default_connection')])
        ->tag('doctrine.event_listener', ['event' => 'postLoad'])
        ->set(FailOnUserRegistered::class)
        ->tag('kernel.event_listener', ['event' => UserRegistered::class])
        ->set(PwnedPasswordsStub::class)
        ->set(PaymentProviderStub::class)
        ->alias(PaymentProvider::class, PaymentProviderStub::class)->public();
};
