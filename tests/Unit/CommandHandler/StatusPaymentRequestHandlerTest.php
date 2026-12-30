<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUApiException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUAuthenticationException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUTransportException;
use Refberg\SyliusPayUPlugin\Api\Model\PayUOrder;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPayUPlugin\CommandHandler\StatusPaymentRequestHandler;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolver;
use Refberg\SyliusPayUPlugin\Config\PayUCredentials;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPayUPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizerInterface;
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
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusPayUPlugin\Support\FakePayU;
use Tests\Refberg\SyliusPayUPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPayUPlugin\Support\PaymentStateMachine;
use function array_filter;
use function array_values;
use function in_array;

final class StatusPaymentRequestHandlerTest extends TestCase
{
    /** @var list<array{string, string|null}> request state and payment method code at each save */
    private array $saved = [];

    #[TestWith(['COMPLETED', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['CANCELED', PaymentRequestInterface::STATE_FAILED])]
    #[TestWith(['PENDING', PaymentRequestInterface::STATE_PROCESSING])]
    public function test_capture_request_of_the_checked_payu_order_is_closed_by_its_final_status(string $payuStatus, string $expectedState): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1']);

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER1');
        $otherOrderCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER2');
        $cancelledCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_CANCELLED, 'ORDER1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $requests = [$capture, $otherOrderCapture, $cancelledCapture, $statusRequest];

        $this->handle($statusRequest, $requests, $payuStatus);

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(['redirect_url' => 'https://merch-prod.snd.payu.com/pay/?orderId=ORDER1', 'order_id' => 'ORDER1'], $capture->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherOrderCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $cancelledCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith(['COMPLETED', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['CANCELED', PaymentRequestInterface::STATE_FAILED])]
    public function test_capture_request_left_processing_for_an_already_finished_payu_order_is_closed(string $payuStatus, string $expectedState): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1']);
        $details = PaymentDetails::of($payment);
        $details->recordOrderStatus('ORDER1', $payuStatus);
        $details->save();

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], 'NEW');

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_api_error_fails_the_request_and_keeps_the_payment(): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new PayUApiException('Retrieving PayU order failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$capture, $statusRequest], $synchronizer, $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Retrieving PayU order failed (HTTP 503).'], $statusRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'reason' => 'Retrieving PayU order failed (HTTP 503).'], $logger->records[0]['context']);
    }

    #[TestWith([new PayUApiException('failed', 503)])]
    #[TestWith([new PayUAuthenticationException('failed')])]
    public function test_older_paid_order_completes_the_payment_when_reading_the_newest_one_fails(PayUException $exception): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER1');
        $newestCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'ORDER2');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (PaymentInterface $synchronized, string $orderId): string => 'ORDER2' === $orderId
            ? throw $exception
            : (new PaymentStateApplier(new PaymentStateMachine()))->apply($synchronized, new PayUOrder($orderId, null, PayUOrder::STATUS_COMPLETED, 1500, 'PLN', null)));

        $this->invoke($statusRequest, [$capture, $newestCapture, $statusRequest], $synchronizer);

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('ORDER1', PaymentDetails::of($payment)->getCompletedOrderId());
        self::assertSame($method, $payment->getMethod());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $newestCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'failed'], $statusRequest->getResponseData());
    }

    /**
     * @param list<string> $expectedChecks
     */
    #[TestWith([new PayUApiException('ORDER3 failed', 503), ['ORDER3', 'ORDER2', 'ORDER1'], 'ORDER3 failed'])]
    #[TestWith([new PayUTransportException('unreachable'), ['ORDER3'], 'unreachable'])]
    public function test_only_an_unreachable_payu_stops_the_check_and_the_first_error_is_reported(PayUException $exception, array $expectedChecks, string $expectedReason): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2', 'ORDER3']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId) use (&$checked, $exception): string {
            $checked[] = $orderId;

            throw 'ORDER3' === $orderId ? $exception : new PayUApiException($orderId . ' failed', 404);
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger);

        self::assertSame($expectedChecks, $checked);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => $expectedReason], $statusRequest->getResponseData());
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Could not check PayU order status.',
            'context' => ['payment_id' => 42, 'reason' => $expectedReason],
        ]], $logger->records);
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_paid_method_is_restored_when_reading_an_older_order_fails(): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (PaymentInterface $synchronized, string $orderId): string => 'ORDER2' === $orderId
            ? PaymentStateApplierInterface::RESULT_COMPLETED
            : throw new PayUApiException('Retrieving PayU order failed (HTTP 503).', 503));

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame($method, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_FAILED, 'BANK_TRANSFER']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => 'ORDER2']], PaymentDetails::of($payment)->warnings());
    }

    #[TestWith([false, PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith([true, PaymentRequestInterface::STATE_FAILED])]
    public function test_paid_order_cancels_the_other_open_order_before_the_paid_method_is_restored(bool $olderOrderFails, string $expectedState): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId) use ($olderOrderFails): string {
            if ('ORDER1' === $orderId) {
                return $olderOrderFails ? throw new PayUApiException('Retrieving PayU order failed (HTTP 503).', 503) : PaymentStateApplierInterface::RESULT_UNCHANGED;
            }
            $details = PaymentDetails::of($synchronized);
            $details->recordOrderStatus($orderId, PayUOrder::STATUS_COMPLETED);
            $details->save();

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        $canceled = [];
        $client = self::createStub(PayUClientInterface::class);
        $client->method('cancelOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$canceled, $payment): void {
            $canceled[] = [$orderId, $payment->getMethod()?->getCode()];
        });
        $client->method('retrieveOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$canceled): PayUOrder {
            return new PayUOrder($orderId, null, [] === $canceled ? PayUOrder::STATUS_NEW : PayUOrder::STATUS_CANCELED, 1500, 'PLN', null);
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, client: $client);

        self::assertSame([['ORDER1', 'BANK_TRANSFER']], $canceled);
        self::assertSame(PayUOrder::STATUS_CANCELED, PaymentDetails::of($payment)->getOrderStatus('ORDER1'));
        self::assertSame($method, $payment->getMethod());
        self::assertSame($expectedState, $statusRequest->getState());
    }

    public function test_other_orders_are_not_cancelled_when_no_order_completes_the_payment(): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_UNCHANGED);
        $client = $this->createMock(PayUClientInterface::class);
        $client->expects(self::never())->method('retrieveOrder');
        $client->expects(self::never())->method('cancelOrder');

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, client: $client);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_paid_order_of_the_current_method_does_not_save_the_request(): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_COMPLETED);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame([], $this->saved);
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_invalid_configuration_fails_the_request(): void
    {
        $method = self::payuMethod();
        $method->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $payment = self::payment($method, ['ORDER1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Payment method "PAYU" is missing the PayU "posId" setting.'], $statusRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_three_newest_open_orders_are_checked_and_only_a_completed_one_restores_the_paid_method(): void
    {
        $method = self::payuMethod();
        $payment = self::payment($method, ['ORDER1', 'ORDER2', 'ORDER3', 'ORDER4']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId) use (&$checked): string {
            $checked[] = $orderId;
            $details = PaymentDetails::of($synchronized);
            $details->recordOrderStatus($orderId, 'PENDING');
            $details->save();

            return 'ORDER3' === $orderId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock')->with($payment);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, locker: $locker);

        self::assertSame(['ORDER4', 'ORDER3', 'ORDER2'], $checked);
        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => 'ORDER3']], PaymentDetails::of($payment)->warnings());
        self::assertSame(['payment_state' => PaymentInterface::STATE_NEW, 'order_id' => 'ORDER4', 'payu_status' => 'PENDING'], $statusRequest->getResponseData());
    }

    public function test_each_open_order_is_checked_with_the_method_that_created_it_and_that_method_is_restored(): void
    {
        $paidMethod = self::payuMethod();
        $method = self::payuMethod('PAYU2', '999999');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER1', '000000001-42-ORDER1', 1500, 'PLN', 'PAYU');
        $details->addOrder('ORDER2', '000000001-42-ORDER2', 1500, 'PLN', 'PAYU2');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'PAYU'])->willReturn($paidMethod);
        $checkedWithPosIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId, PayUCredentials $credentials) use (&$checkedWithPosIds): string {
            $checkedWithPosIds[$orderId] = $credentials->posId;

            return 'ORDER1' === $orderId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['ORDER2' => '999999', 'ORDER1' => FakePayU::POS_ID], $checkedWithPosIds);
        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_COMPLETED, 'PAYU2']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => 'ORDER1']], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([null, true])]
    #[TestWith(['PAYU', false])]
    #[TestWith(['UNKNOWN', true])]
    public function test_order_without_a_known_creating_method_is_checked_with_the_request_method(?string $methodCode, bool $withRepository): void
    {
        $method = self::payuMethod('PAYU2', '999999');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER1', '000000001-42-ORDER1', 1500, 'PLN', $methodCode);
        $details->save();
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = null;
        if ($withRepository) {
            $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
            $paymentMethodRepository->method('findOneBy')->willReturn(null);
        }
        $checkedWithPosIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId, PayUCredentials $credentials) use (&$checkedWithPosIds): string {
            $checkedWithPosIds[$orderId] = $credentials->posId;

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['ORDER1' => '999999'], $checkedWithPosIds);
        self::assertSame($method, $payment->getMethod());
    }

    public function test_open_order_of_an_unconfigured_method_is_skipped_and_the_other_orders_are_checked(): void
    {
        $unconfiguredMethod = self::payuMethod();
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $method = self::payuMethod('PAYU2', '999999');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER1', '000000001-42-ORDER1', 1500, 'PLN', 'PAYU2');
        $details->addOrder('ORDER2', '000000001-42-ORDER2', 1500, 'PLN', 'PAYU');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unconfiguredMethod);
        $checkedOrderIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId) use (&$checkedOrderIds): string {
            $checkedOrderIds[] = $orderId;

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['ORDER1'], $checkedOrderIds);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Skipped PayU order status check: the payment method that created the order is not usable.',
            'context' => ['payment_id' => 42, 'payu_order_id' => 'ORDER2', 'reason' => 'Payment method "PAYU" is missing the PayU "posId" setting.'],
        ]], $logger->records);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame($method, $payment->getMethod());
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     */
    private function handle(PaymentRequestInterface $statusRequest, array $requests, string $payuStatus): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId) use ($payuStatus): string {
            $details = PaymentDetails::of($synchronized);
            $details->recordOrderStatus($orderId, $payuStatus);
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, $requests, $synchronizer);
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function invoke(PaymentRequestInterface $statusRequest, array $requests, PaymentSynchronizerInterface $synchronizer, MemoryLogger $logger = new MemoryLogger(), ?PaymentLockerInterface $locker = null, ?PaymentMethodRepositoryInterface $paymentMethodRepository = null, ?PayUClientInterface $client = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($statusRequest);

        $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
        $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
            static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
        );
        $paymentRequestRepository->method('add')->willReturnCallback(function (PaymentRequestInterface $request): void {
            $this->saved[] = [$request->getState(), $request->getPayment()->getMethod()?->getCode()];
        });

        $handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
            $client,
        );

        $handler(new StatusPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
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

    /**
     * @param list<string> $orderIds
     */
    private static function payment(PaymentMethod $method, array $orderIds): Payment
    {
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setState(PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        foreach ($orderIds as $orderId) {
            $details->addOrder($orderId, '000000001-42-' . $orderId, 1500, 'PLN');
        }
        $details->save();

        return $payment;
    }

    private static function request(PaymentInterface $payment, PaymentMethod $method, string $action, string $state, ?string $orderId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState($state);
        if (null !== $orderId) {
            $request->setResponseData(['redirect_url' => 'https://merch-prod.snd.payu.com/pay/?orderId=' . $orderId, 'order_id' => $orderId]);
        }

        return $request;
    }
}
