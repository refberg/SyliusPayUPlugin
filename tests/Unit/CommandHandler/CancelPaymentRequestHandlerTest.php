<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUApiException;
use Refberg\SyliusPayUPlugin\Api\Model\PayUOrder;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusPayUPlugin\CommandHandler\CancelPaymentRequestHandler;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolver;
use Refberg\SyliusPayUPlugin\Config\PayUCredentials;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPayUPlugin\PayUGateway;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Tests\Refberg\SyliusPayUPlugin\Support\FakePayU;
use Tests\Refberg\SyliusPayUPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPayUPlugin\Support\PaymentStateMachine;
use function count;

final class CancelPaymentRequestHandlerTest extends TestCase
{
    public function test_order_that_cannot_be_read_after_the_cancel_fails_the_request(): void
    {
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willThrowException(new PayUApiException('Retrieving PayU order failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['ORDER1'], $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Retrieving PayU order failed (HTTP 503).'], $request->getResponseData());
        self::assertSame(PayUOrder::STATUS_NEW, PaymentDetails::of($payment)->getOrderStatus('ORDER1'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
    }

    #[TestWith([PayUOrder::STATUS_NEW])]
    #[TestWith([PayUOrder::STATUS_WAITING_FOR_CONFIRMATION])]
    #[TestWith([PayUOrder::STATUS_COMPLETED])]
    public function test_order_that_is_not_canceled_after_the_cancel_fails_the_request(string $status): void
    {
        $reason = 'PayU order "ORDER1" is "' . $status . '" after the cancel request.';
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturn(self::order('ORDER1', $status));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['ORDER1'], $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => $reason], $request->getResponseData());
        self::assertSame(PayUOrder::STATUS_NEW, PaymentDetails::of($payment)->getOrderStatus('ORDER1'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'payu_order_id' => 'ORDER1', 'reason' => $reason], $logger->records[0]['context']);
    }

    public function test_order_still_pending_after_the_cancel_leaves_the_request_processing(): void
    {
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => self::order(
            $orderId,
            'ORDER2' === $orderId ? PayUOrder::STATUS_PENDING : PayUOrder::STATUS_CANCELED,
        ));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['ORDER1', 'ORDER2'], $logger);

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $request->getState());
        self::assertSame(['canceled_order_ids' => ['ORDER1'], 'unconfirmed_order_ids' => ['ORDER2']], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(PayUOrder::STATUS_PENDING, $details->getOrderStatus('ORDER2'));
        self::assertSame(PayUOrder::STATUS_CANCELED, $details->getOrderStatus('ORDER1'));
        self::assertSame([[
            'level' => 'warning',
            'message' => 'PayU accepted the cancel request but has not confirmed it yet; check the order in the PayU panel if it stays open.',
            'context' => ['payment_id' => 42, 'payu_order_id' => 'ORDER2', 'payu_status' => 'PENDING'],
        ]], $logger->records);
    }

    public function test_error_for_one_order_fails_the_request_when_another_one_is_still_pending(): void
    {
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => 'ORDER2' === $orderId
            ? self::order($orderId, PayUOrder::STATUS_PENDING)
            : throw new PayUApiException('Retrieving PayU order failed (HTTP 503).', 503));

        [$payment, $request] = $this->handle($client, ['ORDER1', 'ORDER2']);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Retrieving PayU order failed (HTTP 503).'], $request->getResponseData());
        self::assertSame(PayUOrder::STATUS_PENDING, PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
    }

    public function test_canceled_order_is_recorded_when_another_order_of_the_payment_stays_completed(): void
    {
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => self::order(
            $orderId,
            'ORDER1' === $orderId ? PayUOrder::STATUS_CANCELED : PayUOrder::STATUS_COMPLETED,
        ));

        [$payment, $request] = $this->handle($client, ['ORDER1', 'ORDER2']);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'PayU order "ORDER2" is "COMPLETED" after the cancel request.'], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(PayUOrder::STATUS_CANCELED, $details->getOrderStatus('ORDER1'));
        self::assertSame(PayUOrder::STATUS_NEW, $details->getOrderStatus('ORDER2'));
    }

    /**
     * @param array<string, mixed> $responseData
     */
    #[TestWith([false, PayUOrder::STATUS_CANCELED, ['canceled_order_ids' => ['ORDER2', 'ORDER1']]])]
    #[TestWith([true, PayUOrder::STATUS_NEW, ['error' => 'Canceling PayU order failed (HTTP 500).']])]
    public function test_every_open_order_is_canceled_even_after_a_failure(bool $firstCancelFails, string $firstOrderStatus, array $responseData): void
    {
        $cancelCalls = [];
        $client = $this->createMock(PayUClientInterface::class);
        $client->expects(self::exactly(2))->method('cancelOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$cancelCalls, $firstCancelFails): void {
            $cancelCalls[] = $orderId;
            if ($firstCancelFails && 1 === count($cancelCalls)) {
                throw new PayUApiException('Canceling PayU order failed (HTTP 500).', 500);
            }
        });
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => self::order($orderId, PayUOrder::STATUS_CANCELED));
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');

        [$payment, $request] = $this->handle($client, ['ORDER1', 'ORDER2'], locker: $locker);

        self::assertSame(['ORDER2', 'ORDER1'], $cancelCalls);
        self::assertSame($responseData, $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame($firstOrderStatus, $details->getOrderStatus('ORDER2'));
        self::assertSame(PayUOrder::STATUS_CANCELED, $details->getOrderStatus('ORDER1'));
    }

    public function test_each_open_order_is_canceled_with_the_method_that_created_it(): void
    {
        $calls = [];
        $client = self::createStub(PayUClientInterface::class);
        $client->method('cancelOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$calls): void {
            $calls[] = ['cancel', $orderId, $credentials->posId];
        });
        $client->method('retrieveOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$calls): PayUOrder {
            $calls[] = ['retrieve', $orderId, $credentials->posId];

            return self::order($orderId, PayUOrder::STATUS_CANCELED);
        });
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'PAYU2'])->willReturn(self::payuMethod('PAYU2', '999999'));

        [, $request] = $this->handle($client, ['ORDER1', 'ORDER2'], orderMethodCodes: ['ORDER1' => 'PAYU2', 'ORDER2' => 'PAYU'], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([
            ['cancel', 'ORDER2', FakePayU::POS_ID],
            ['retrieve', 'ORDER2', FakePayU::POS_ID],
            ['cancel', 'ORDER1', '999999'],
            ['retrieve', 'ORDER1', '999999'],
        ], $calls);
        self::assertSame(['canceled_order_ids' => ['ORDER2', 'ORDER1']], $request->getResponseData());
    }

    public function test_unconfigured_method_of_one_order_does_not_stop_canceling_the_others(): void
    {
        $client = $this->createMock(PayUClientInterface::class);
        $client->expects(self::once())->method('cancelOrder')->with(self::anything(), 'ORDER2');
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => self::order($orderId, PayUOrder::STATUS_CANCELED));
        $unconfiguredMethod = self::payuMethod('PAYU2', '999999');
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unconfiguredMethod);
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['ORDER1', 'ORDER2'], $logger, orderMethodCodes: ['ORDER1' => 'PAYU2'], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment method "PAYU2" is missing the PayU "posId" setting.'], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(PayUOrder::STATUS_NEW, $details->getOrderStatus('ORDER1'));
        self::assertSame(PayUOrder::STATUS_CANCELED, $details->getOrderStatus('ORDER2'));
        self::assertSame(['payment_id' => 42, 'payu_order_id' => 'ORDER1', 'reason' => 'Payment method "PAYU2" is missing the PayU "posId" setting.'], $logger->records[0]['context'] ?? null);
    }

    /**
     * @param list<string> $orderIds
     * @param array<string, string> $orderMethodCodes
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     *
     * @return array{Payment, PaymentRequestInterface}
     */
    private function handle(
        PayUClientInterface $client,
        array $orderIds,
        MemoryLogger $logger = new MemoryLogger(),
        ?PaymentLockerInterface $locker = null,
        array $orderMethodCodes = [],
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ): array {
        $method = self::payuMethod();
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setState(PaymentInterface::STATE_CANCELLED);
        $details = PaymentDetails::of($payment);
        foreach ($orderIds as $orderId) {
            $details->addOrder($orderId, '000000001-42-' . $orderId, 1500, 'PLN', $orderMethodCodes[$orderId] ?? null);
        }
        $details->save();

        $request = new PaymentRequest($payment, $method);
        $request->setAction(PaymentRequestInterface::ACTION_CANCEL);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($request);

        $handler = new CancelPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $client,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentMethodRepository,
        );

        $handler(new CancelPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        return [$payment, $request];
    }

    private static function order(string $orderId, string $status): PayUOrder
    {
        return new PayUOrder($orderId, '000000001-42-' . $orderId, $status, 1500, 'PLN', FakePayU::POS_ID);
    }

    private static function payuMethod(string $code = 'PAYU', string $posId = FakePayU::POS_ID): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(PayUGateway::FACTORY_NAME);
        $gatewayConfig->setConfig([
            'environment' => 'sandbox',
            'pos_id' => $posId,
            'second_key' => FakePayU::SECOND_KEY,
            'oauth_client_id' => FakePayU::CLIENT_ID,
            'oauth_client_secret' => FakePayU::CLIENT_SECRET,
        ]);
        $method = new PaymentMethod();
        $method->setCode($code);
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }
}
