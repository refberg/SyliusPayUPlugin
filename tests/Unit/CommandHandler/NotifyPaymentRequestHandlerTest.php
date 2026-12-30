<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUApiException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUAuthenticationException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUTransportException;
use Refberg\SyliusPayUPlugin\Api\Model\PayUOrder;
use Refberg\SyliusPayUPlugin\Api\Model\RefundCreated;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPayUPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolver;
use Refberg\SyliusPayUPlugin\Config\PayUCredentials;
use Refberg\SyliusPayUPlugin\EventListener\CaptureCancelledListener;
use Refberg\SyliusPayUPlugin\Notification\NotificationParser;
use Refberg\SyliusPayUPlugin\Order\PayUOrderValidator;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPayUPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizer;
use Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPayUPlugin\PayUGateway;
use Refberg\SyliusPayUPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Tests\Refberg\SyliusPayUPlugin\Support\FakePayU;
use Tests\Refberg\SyliusPayUPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPayUPlugin\Support\PaymentStateMachine;
use function array_column;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_shift;
use function array_values;
use function count;
use function is_string;
use function json_encode;
use function str_starts_with;
use const JSON_THROW_ON_ERROR;

final class NotifyPaymentRequestHandlerTest extends TestCase
{
    private const HASH = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

    /** @var list<string> PayU API calls as "METHOD orderId" */
    private array $payuCalls = [];

    public function test_invalid_configuration_fails_the_request(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        $method = self::payuMethod();
        $method->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Payment method "PAYU" is missing the PayU "posId" setting.'], $paymentRequest->getResponseData());
    }

    public function test_rejected_notification_fails_the_request_without_locking_or_api_calls(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        $synchronizer->expects(self::never())->method('retrieveRefund');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::never())->method('lock');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'), 'wrong-key', locker: $locker);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Invalid notification signature or body.'], $paymentRequest->getResponseData());
    }

    public function test_order_not_linked_to_the_payment_is_rejected(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('OTHER'));

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'PayU order is not linked to this payment.'], $paymentRequest->getResponseData());
    }

    #[TestWith([500])]
    #[TestWith([503])]
    #[TestWith([401])]
    #[TestWith([403])]
    public function test_errors_worth_a_retry_are_rethrown(int $httpStatus): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new PayUApiException('failed', $httpStatus));
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'));

        try {
            $handler(new NotifyPaymentRequest(self::HASH));
            self::fail('Expected an exception.');
        } catch (PayUApiException) {
            self::assertSame(PaymentRequestInterface::STATE_NEW, $paymentRequest->getState());
        }
    }

    public function test_permanent_api_error_fails_the_request(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new PayUApiException('Retrieving PayU order failed (HTTP 400).', 400));
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'));

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Retrieving PayU order failed (HTTP 400).'], $paymentRequest->getResponseData());
    }

    #[TestWith([500, true])]
    #[TestWith([401, true])]
    #[TestWith([403, true])]
    #[TestWith([404, false])]
    public function test_refund_api_error_follows_the_retry_policy(int $httpStatus, bool $rethrown): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willThrowException(new PayUApiException('failed', $httpStatus));
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'FINALIZED', 1500));
        self::recordRefund($payment);

        try {
            $handler(new NotifyPaymentRequest(self::HASH));
            self::assertFalse($rethrown);
            self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        } catch (PayUApiException) {
            self::assertTrue($rethrown);
            self::assertSame(PaymentRequestInterface::STATE_NEW, $paymentRequest->getState());
        }
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('PENDING', PaymentDetails::of($payment)->refunds()['r-1']['status'] ?? null);
    }

    public function test_refund_not_listed_by_the_api_fails_the_request_and_changes_nothing(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(null);
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'FINALIZED', 1500));
        self::recordRefund($payment);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'The PayU API does not list this refund for the order.'], $paymentRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('PENDING', PaymentDetails::of($payment)->refunds()['r-1']['status'] ?? null);
    }

    public function test_refund_state_comes_from_the_api_not_from_the_notification(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::once())->method('retrieveRefund')
            ->with(self::isInstanceOf(PaymentInterface::class), 'ORDER1', '5000000001', self::anything())
            ->willReturn(new RefundCreated('5000000001', 'r-1', RefundCreated::STATUS_FINALIZED, 1500, 'PLN'));
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'PENDING', 1));
        self::recordRefund($payment);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(['type' => 'refund', 'refund_status' => 'FINALIZED'], $paymentRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
        self::assertSame('FINALIZED', PaymentDetails::of($payment)->refunds()['r-1']['status'] ?? null);
    }

    #[TestWith([RefundCreated::STATUS_FINALIZED])]
    #[TestWith([RefundCreated::STATUS_CANCELED])]
    public function test_final_status_not_yet_shown_by_the_api_is_retried_without_changing_the_state(string $notifiedStatus): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('5000000001', 'r-1', 'PENDING', 1500, 'PLN'));
        $logger = new MemoryLogger();
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', $notifiedStatus, 1500), logger: $logger);
        self::recordRefund($payment);

        try {
            $handler(new NotifyPaymentRequest(self::HASH));
            self::fail('Expected an exception.');
        } catch (PayUApiException $exception) {
            self::assertTrue($exception->isTransient());
            self::assertSame(503, $exception->getHttpStatusCode());
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $paymentRequest->getState());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('PENDING', PaymentDetails::of($payment)->refunds()['r-1']['status'] ?? null);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'PayU API does not show the notified final refund status yet; the notification will be retried.',
            'context' => [
                'payment_id' => 42,
                'payu_order_id' => 'ORDER1',
                'payu_refund_id' => '5000000001',
                'notified_status' => $notifiedStatus,
                'api_status' => 'PENDING',
            ],
        ]], $logger->records);
    }

    public function test_sylius_refund_notification_is_not_also_recorded_as_external(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('5000000002', 'r-1', RefundCreated::STATUS_FINALIZED, 1500, 'PLN'));
        [$handler, , $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000002', 'FINALIZED', 1500));
        self::recordRefund($payment);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(['r-1'], array_keys(PaymentDetails::of($payment)->refunds()));
        self::assertSame(1500, PaymentDetails::of($payment)->finalizedRefundAmount());
    }

    public function test_refund_notification_without_refund_id_fails_the_request(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('retrieveRefund');
        $synchronizer->expects(self::never())->method('synchronize');
        $body = json_encode(['orderId' => 'ORDER1', 'refund' => ['status' => 'FINALIZED', 'amount' => '1500', 'currencyCode' => 'PLN']], JSON_THROW_ON_ERROR);
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, $body);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
    }

    public function test_canceled_refund_is_logged_as_error(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('5000000001', 'r-1', RefundCreated::STATUS_CANCELED, 1500, 'PLN'));
        $logger = new MemoryLogger();
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'CANCELED', 1500), logger: $logger);
        self::recordRefund($payment);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
        self::assertSame(['error'], array_column($logger->records, 'level'));
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
    }

    public function test_duplicate_finalized_refund_notification_refunds_the_payment_once(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('5000000001', 'r-1', RefundCreated::STATUS_FINALIZED, 1500, 'PLN'));
        $stateMachine = new PaymentStateMachine();
        [$handler, , $payment, $method] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'FINALIZED', 1500), stateMachine: $stateMachine);
        self::recordRefund($payment);
        [$duplicate] = $this->handler($synchronizer, self::refundBody('ORDER1', '5000000001', 'FINALIZED', 1500), method: $method, payment: $payment, stateMachine: $stateMachine);

        $handler(new NotifyPaymentRequest(self::HASH));
        $duplicate(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
        self::assertCount(1, array_filter($stateMachine->applied, static fn (array $applied): bool => PaymentTransitions::TRANSITION_REFUND === $applied[1]));
    }

    public function test_external_refund_of_another_payu_order_is_ignored(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('7000000001', null, RefundCreated::STATUS_FINALIZED, 1500, 'PLN'));
        [$handler, $paymentRequest, $payment] = $this->handler($synchronizer, self::refundBody('ORDER2', '7000000001', 'FINALIZED', 1500));

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    #[TestWith([1501])]
    #[TestWith([0])]
    public function test_external_refund_outside_the_payment_amount_is_ignored(int $amount): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('7000000001', null, RefundCreated::STATUS_FINALIZED, $amount, 'PLN'));
        [$handler, , $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '7000000001', 'FINALIZED', 1500));

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    public function test_duplicate_external_refund_notification_is_recorded_once(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('7000000001', null, RefundCreated::STATUS_FINALIZED, 1000, 'PLN'));
        [$handler, , $payment, $method] = $this->handler($synchronizer, self::refundBody('ORDER1', '7000000001', 'FINALIZED', 1000));
        [$duplicate] = $this->handler($synchronizer, self::refundBody('ORDER1', '7000000001', 'FINALIZED', 1000), method: $method, payment: $payment);

        $handler(new NotifyPaymentRequest(self::HASH));
        $duplicate(new NotifyPaymentRequest(self::HASH));

        self::assertCount(1, PaymentDetails::of($payment)->refunds());
        self::assertSame(1000, PaymentDetails::of($payment)->finalizedRefundAmount());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
    }

    public function test_external_refund_of_the_whole_payment_refunds_it(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('retrieveRefund')->willReturn(new RefundCreated('7000000001', null, RefundCreated::STATUS_FINALIZED, 1500, 'PLN'));
        [$handler, , $payment] = $this->handler($synchronizer, self::refundBody('ORDER1', '7000000001', 'PENDING', 1));

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
        self::assertSame(1500, PaymentDetails::of($payment)->finalizedRefundAmount());
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    public function test_only_a_completed_order_restores_the_paid_method(string $result, bool $restored): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn($result);
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');
        [$handler, $paymentRequest, $payment, $method] = $this->handler($synchronizer, self::orderBody('ORDER1'), locker: $locker);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame($restored ? $method : $otherMethod, $payment->getMethod());
        self::assertSame([
            'type' => 'order',
            'order_id' => 'ORDER1',
            'result' => $result,
            'payment_state' => PaymentInterface::STATE_COMPLETED,
        ], $paymentRequest->getResponseData());
    }

    public function test_only_capture_requests_of_the_notified_order_are_closed(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (Payment $payment, string $orderId): string {
            $details = PaymentDetails::of($payment);
            $details->recordOrderStatus($orderId, PayUOrder::STATUS_COMPLETED);
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $method = self::payuMethod();
        $payment = self::paidPayment($method);
        $details = PaymentDetails::of($payment);
        $details->recordOrderStatus('ORDER2', PayUOrder::STATUS_CANCELED);
        $details->save();
        $capture = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, 'ORDER1');
        $otherOrderCapture = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, 'ORDER2');
        $captureWithoutOrder = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, null);
        $refund = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_REFUND, 'ORDER1');
        $repository = self::createStub(PaymentRequestRepositoryInterface::class);
        $repository->method('findByPaymentIdAndStates')->willReturn([$otherOrderCapture, $captureWithoutOrder, $refund, $capture]);
        [$handler] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method, payment: $payment, paymentRequestRepository: $repository);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherOrderCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $captureWithoutOrder->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $refund->getState());
    }

    /**
     * @param list<string> $unconfirmedOrderIds
     * @param array<string, mixed> $responseData
     */
    #[TestWith([['ORDER1'], 'CANCELED', PaymentRequestInterface::STATE_COMPLETED, ['canceled_order_ids' => ['ORDER3', 'ORDER1']]])]
    #[TestWith([['ORDER2', 'ORDER1'], 'COMPLETED', PaymentRequestInterface::STATE_FAILED, ['error' => 'PayU order "ORDER1" is "COMPLETED" after the cancel request.']])]
    #[TestWith([['ORDER2', 'ORDER1'], 'CANCELED', PaymentRequestInterface::STATE_PROCESSING, ['canceled_order_ids' => ['ORDER3'], 'unconfirmed_order_ids' => ['ORDER2', 'ORDER1']]])]
    #[TestWith([['ORDER1'], 'PENDING', PaymentRequestInterface::STATE_PROCESSING, ['canceled_order_ids' => ['ORDER3'], 'unconfirmed_order_ids' => ['ORDER1']]])]
    public function test_cancel_request_is_closed_when_payu_finishes_its_unconfirmed_orders(array $unconfirmedOrderIds, string $notifiedStatus, string $expectedState, array $responseData): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (Payment $payment, string $orderId) use ($notifiedStatus): string {
            $details = PaymentDetails::of($payment);
            $details->recordOrderStatus($orderId, $notifiedStatus);
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $method = self::payuMethod();
        $payment = self::openPayment($method, ['ORDER2']);
        $payment->setState(PaymentInterface::STATE_CANCELLED);
        $cancel = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CANCEL, null);
        $cancel->setResponseData(['canceled_order_ids' => ['ORDER3'], 'unconfirmed_order_ids' => $unconfirmedOrderIds]);
        $capture = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, 'ORDER1');
        $repository = self::createStub(PaymentRequestRepositoryInterface::class);
        $repository->method('findByPaymentIdAndStates')->willReturn([$cancel, $capture]);
        [$handler] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method, payment: $payment, paymentRequestRepository: $repository);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame($expectedState, $cancel->getState());
        self::assertSame($responseData, $cancel->getResponseData());
        self::assertSame('PENDING' === $notifiedStatus, PaymentRequestInterface::STATE_PROCESSING === $capture->getState());
    }

    #[TestWith(['CANCELED'])]
    #[TestWith(['COMPLETED'])]
    public function test_cancel_request_stays_processing_when_the_finished_order_has_another_amount(string $status): void
    {
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturn(new PayUOrder('ORDER1', '000000001-42-ORDER1', $status, 1400, 'PLN', FakePayU::POS_ID));
        $logger = new MemoryLogger();
        $synchronizer = new PaymentSynchronizer($client, new PayUOrderValidator(), new PaymentStateApplier(new PaymentStateMachine()), $logger);
        $method = self::payuMethod();
        $payment = self::openPayment($method, []);
        $payment->setState(PaymentInterface::STATE_CANCELLED);
        $cancel = self::processingRequest($payment, $method, PaymentRequestInterface::ACTION_CANCEL, null);
        $responseData = ['canceled_order_ids' => [], 'unconfirmed_order_ids' => ['ORDER1']];
        $cancel->setResponseData($responseData);
        $repository = self::createStub(PaymentRequestRepositoryInterface::class);
        $repository->method('findByPaymentIdAndStates')->willReturn([$cancel]);
        [$handler] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method, payment: $payment, logger: $logger, paymentRequestRepository: $repository);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $cancel->getState());
        self::assertSame($responseData, $cancel->getResponseData());
        self::assertSame([[
            'level' => 'error',
            'message' => 'PayU order does not match the Sylius payment; state not changed.',
            'context' => ['payment_id' => 42, 'payu_order_id' => 'ORDER1', 'errors' => ['amount does not match']],
        ]], $logger->records);
    }

    #[TestWith(['NEW'])]
    #[TestWith(['PENDING'])]
    #[TestWith(['WAITING_FOR_CONFIRMATION'])]
    public function test_other_open_order_is_cancelled_and_its_status_is_read_again(string $status): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2'], ['GET ORDER2' => [$status, 'CANCELED']]);

        self::assertSame(['GET ORDER1', 'GET ORDER2', 'DELETE ORDER2', 'GET ORDER2'], $this->payuCalls);
        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame('ORDER1', PaymentDetails::of($payment)->getCompletedOrderId());
        self::assertSame([], $logger->records);
    }

    /**
     * @param list<array{type: string, order_id: string}> $warnings
     */
    #[TestWith(['COMPLETED', 1500, [['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => 'ORDER2']]])]
    #[TestWith(['COMPLETED', 1400, []])]
    #[TestWith(['CANCELED', 1500, []])]
    #[TestWith(['CANCELED', 1400, []])]
    public function test_other_order_with_a_final_status_is_never_cancelled(string $status, int $amount, array $warnings): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2'], ['GET ORDER2' => [$status]], $amount);

        self::assertNotContains('DELETE ORDER2', $this->payuCalls);
        self::assertSame($status, PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame($warnings, PaymentDetails::of($payment)->warnings());
        self::assertSame([], $logger->records);
    }

    public function test_other_order_with_another_amount_is_cancelled_without_an_error(): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2'], ['GET ORDER2' => ['NEW', 'CANCELED']], 1400);

        self::assertContains('DELETE ORDER2', $this->payuCalls);
        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame([], $logger->records);
    }

    public function test_other_order_paid_just_before_the_cancel_request_is_a_duplicate_payment(): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2'], ['GET ORDER2' => ['PENDING', 'COMPLETED']]);

        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => 'ORDER2']], PaymentDetails::of($payment)->warnings());
        self::assertSame('ORDER1', PaymentDetails::of($payment)->getCompletedOrderId());
        self::assertSame([], $logger->records);
    }

    #[TestWith(['NEW'])]
    #[TestWith(['WAITING_FOR_CONFIRMATION'])]
    public function test_other_order_still_open_after_the_cancel_request_is_logged_and_the_next_one_is_cancelled(string $status): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2', 'ORDER3'], ['GET ORDER3' => ['PENDING', $status], 'GET ORDER2' => ['NEW', 'CANCELED']]);

        self::assertSame($status, PaymentDetails::of($payment)->getOrderStatus('ORDER3'));
        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame([self::cancelError('ORDER3', $status, 'PayU order "ORDER3" is "' . $status . '" after the cancel request.')], $logger->records);
    }

    public function test_other_order_still_pending_after_the_cancel_request_is_only_a_warning_and_the_next_one_is_cancelled(): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2', 'ORDER3'], ['GET ORDER3' => ['NEW', 'PENDING'], 'GET ORDER2' => ['NEW', 'CANCELED']]);

        self::assertSame('PENDING', PaymentDetails::of($payment)->getOrderStatus('ORDER3'));
        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame([[
            'level' => 'warning',
            'message' => 'PayU accepted the cancel request but has not confirmed it yet; check the order in the PayU panel if it stays open.',
            'context' => ['payment_id' => 42, 'payu_order_id' => 'ORDER3', 'payu_status' => 'PENDING'],
        ]], $logger->records);
    }

    /**
     * @param array<string, list<string|PayUException>> $answers
     */
    #[TestWith([['GET ORDER2' => ['PENDING'], 'DELETE ORDER2' => [new PayUApiException('failed', 503)]]])]
    #[TestWith([['GET ORDER2' => ['PENDING', new PayUApiException('failed', 503)]]])]
    public function test_payu_error_for_a_pending_order_is_not_taken_for_an_unconfirmed_cancel(array $answers): void
    {
        [, $logger] = $this->payFirstOrder(['ORDER2'], $answers);

        self::assertSame([self::cancelError('ORDER2', 'PENDING', 'failed')], $logger->records);
    }

    #[TestWith([new PayUApiException('failed', 503)])]
    #[TestWith([new PayUApiException('failed', 401)])]
    #[TestWith([new PayUAuthenticationException('failed')])]
    public function test_payu_error_for_one_order_is_logged_and_the_next_one_is_cancelled(PayUException $exception): void
    {
        [$payment, $logger, $paymentRequest] = $this->payFirstOrder(['ORDER2', 'ORDER3'], ['DELETE ORDER3' => [$exception], 'GET ORDER3' => ['NEW'], 'GET ORDER2' => ['NEW', 'CANCELED']]);

        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus('ORDER2'));
        self::assertSame([self::cancelError('ORDER3', 'NEW', 'failed')], $logger->records);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * @param array<string, list<string|PayUException>> $answers
     * @param list<string> $calls
     */
    #[DataProvider('unreachablePayU')]
    public function test_unreachable_payu_stops_cancelling_and_the_unchecked_orders_are_logged(array $answers, array $calls, ?string $knownStatus): void
    {
        [$payment, $logger, $paymentRequest] = $this->payFirstOrder(['ORDER2', 'ORDER3', 'ORDER4'], $answers);

        self::assertSame(['GET ORDER1', ...$calls], $this->payuCalls);
        self::assertSame([self::cancelError('ORDER4', $knownStatus, 'unreachable'), self::uncheckedError(['ORDER3', 'ORDER2'])], $logger->records);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * @return iterable<string, array{array<string, list<string|PayUException>>, list<string>, string|null}>
     */
    public static function unreachablePayU(): iterable
    {
        $exception = new PayUTransportException('unreachable');

        yield 'first read' => [['GET ORDER4' => [$exception]], ['GET ORDER4'], null];
        yield 'cancel' => [['GET ORDER4' => ['NEW'], 'DELETE ORDER4' => [$exception]], ['GET ORDER4', 'DELETE ORDER4'], 'NEW'];
        yield 'read after the cancel' => [['GET ORDER4' => ['NEW', $exception]], ['GET ORDER4', 'DELETE ORDER4', 'GET ORDER4'], 'NEW'];
    }

    public function test_paid_order_that_cannot_be_verified_is_logged_and_keeps_the_recorded_payment_details(): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2', 'ORDER3', 'ORDER4'], [
            'GET ORDER4' => ['COMPLETED'],
            'GET ORDER3' => ['COMPLETED', new PayUTransportException('unreachable')],
        ]);

        $details = PaymentDetails::of($payment);
        self::assertSame('ORDER1', $details->getCompletedOrderId());
        self::assertSame('COMPLETED', $details->getOrderStatus('ORDER3'));
        self::assertSame('NEW', $details->getOrderStatus('ORDER2'));
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => 'ORDER4']], $details->warnings());
        self::assertSame([
            [
                'level' => 'error',
                'message' => 'Another PayU order of a paid payment is paid too, but it could not be verified; refund it manually in the PayU panel.',
                'context' => ['payment_id' => 42, 'payu_order_id' => 'ORDER3', 'payu_status' => 'COMPLETED', 'reason' => 'unreachable'],
            ],
            self::uncheckedError(['ORDER2']),
        ], $logger->records);
    }

    /**
     * @param list<string|PayUException> $answers
     */
    #[TestWith([['COMPLETED'], 1400])]
    #[TestWith([['COMPLETED', new PayUTransportException('unreachable')], 1500])]
    #[TestWith([['NEW', 'CANCELED'], 1400])]
    public function test_capture_cancelled_after_the_paid_method_is_restored_does_not_cancel_a_finished_order(array $answers, int $amount): void
    {
        [$payment] = $this->payFirstOrder(['ORDER2'], ['GET ORDER2' => $answers], $amount);
        $capture = self::processingRequest($payment, self::payuMethod(), PaymentRequestInterface::ACTION_CAPTURE, 'ORDER2');
        $capture->setState(PaymentRequestInterface::STATE_CANCELLED);
        $client = $this->createMock(PayUClientInterface::class);
        $client->expects(self::never())->method('cancelOrder');

        (new CaptureCancelledListener(new CredentialsResolver(), $client))(new CompletedEvent($capture, new Marking()));
    }

    public function test_only_the_three_newest_other_orders_are_cancelled_and_the_rest_is_logged(): void
    {
        [$payment, $logger] = $this->payFirstOrder(['ORDER2', 'ORDER3', 'ORDER4', 'ORDER5', 'ORDER6'], [
            'GET ORDER6' => ['NEW', 'CANCELED'],
            'GET ORDER5' => ['NEW', 'CANCELED'],
            'GET ORDER4' => ['NEW', 'CANCELED'],
        ]);

        self::assertSame(['DELETE ORDER6', 'DELETE ORDER5', 'DELETE ORDER4'], array_values(array_filter($this->payuCalls, static fn (string $call): bool => str_starts_with($call, 'DELETE'))));
        self::assertSame(['ORDER3', 'ORDER2'], PaymentDetails::of($payment)->getOpenOrderIds());
        self::assertSame([self::uncheckedError(['ORDER3', 'ORDER2'])], $logger->records);
    }

    public function test_other_orders_are_cancelled_with_the_method_that_created_them(): void
    {
        $method = self::payuMethod();
        $unconfiguredMethod = self::payuMethod('PAYU3');
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $payment = self::openPayment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER2', '000000001-42-ORDER2', 1500, 'PLN', 'PAYU2');
        $details->addOrder('ORDER3', '000000001-42-ORDER3', 1500, 'PLN');
        $details->addOrder('ORDER4', '000000001-42-ORDER4', 1500, 'PLN', 'PAYU3');
        $details->save();
        $methods = ['PAYU2' => self::payuMethod('PAYU2', '999999'), 'PAYU3' => $unconfiguredMethod];
        $repository = self::createStub(PaymentMethodRepositoryInterface::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?PaymentMethod => is_string($criteria['code']) ? $methods[$criteria['code']] ?? null : null);
        $posIds = [];
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturn(new PayUOrder('ORDER', null, 'NEW', 1500, 'PLN', null));
        $client->method('cancelOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use (&$posIds): void {
            $posIds[$orderId] = $credentials->posId;
        });
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $orderId): string {
            $details = PaymentDetails::of($synchronized);
            $details->recordOrderStatus($orderId, PayUOrder::STATUS_COMPLETED);
            $details->save();

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        $logger = new MemoryLogger();
        [$handler] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method, payment: $payment, logger: $logger, paymentMethodRepository: $repository, client: $client);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(['ORDER3' => FakePayU::POS_ID, 'ORDER2' => '999999'], $posIds);
        self::assertSame(self::cancelError('ORDER4', null, 'Payment method "PAYU3" is missing the PayU "posId" setting.'), $logger->records[0]);
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING])]
    #[TestWith([PaymentSynchronizerInterface::RESULT_INVALID])]
    public function test_other_orders_are_cancelled_only_when_the_notified_order_completes_the_payment(string $result): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn($result);
        $client = $this->createMock(PayUClientInterface::class);
        $client->expects(self::never())->method('retrieveOrder');
        $client->expects(self::never())->method('cancelOrder');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'), client: $client);

        $handler(new NotifyPaymentRequest(self::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * Handles the notification of the paid ORDER1 for a payment that also has the given open orders.
     *
     * @param list<string> $otherOrderIds
     * @param array<string, list<string|PayUException>> $answers PayU answers by "METHOD orderId", the last one is repeated
     *
     * @return array{Payment, MemoryLogger, PaymentRequestInterface}
     */
    private function payFirstOrder(array $otherOrderIds, array $answers, int $otherOrderAmount = 1500): array
    {
        $answers['GET ORDER1'] = ['COMPLETED'];
        $answer = function (string $call) use (&$answers): string {
            $this->payuCalls[] = $call;
            $queue = $answers[$call] ?? [''];
            $next = $queue[array_key_first($queue)] ?? '';
            if (count($queue) > 1) {
                array_shift($answers[$call]);
            }

            return $next instanceof PayUException ? throw $next : $next;
        };
        $client = self::createStub(PayUClientInterface::class);
        $client->method('retrieveOrder')->willReturnCallback(static fn (PayUCredentials $credentials, string $orderId): PayUOrder => new PayUOrder($orderId, '000000001-42-' . $orderId, $answer('GET ' . $orderId), 'ORDER1' === $orderId ? 1500 : $otherOrderAmount, 'PLN', $credentials->posId));
        $client->method('cancelOrder')->willReturnCallback(static function (PayUCredentials $credentials, string $orderId) use ($answer): void {
            $answer('DELETE ' . $orderId);
        });
        $stateMachine = new PaymentStateMachine();
        $synchronizer = new PaymentSynchronizer($client, new PayUOrderValidator(), new PaymentStateApplier($stateMachine));
        $method = self::payuMethod();
        $payment = self::openPayment($method, $otherOrderIds);
        $logger = new MemoryLogger();
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::orderBody('ORDER1'), method: $method, payment: $payment, stateMachine: $stateMachine, logger: $logger, client: $client);

        $handler(new NotifyPaymentRequest(self::HASH));

        return [$payment, $logger, $paymentRequest];
    }

    /**
     * @param list<string> $otherOrderIds
     */
    private static function openPayment(PaymentMethod $method, array $otherOrderIds): Payment
    {
        $payment = self::paidPayment($method);
        $payment->setState(PaymentInterface::STATE_NEW);
        $payment->setDetails([]);
        $details = PaymentDetails::of($payment);
        foreach (['ORDER1', ...$otherOrderIds] as $orderId) {
            $details->addOrder($orderId, '000000001-42-' . $orderId, 1500, 'PLN');
        }
        $details->save();

        return $payment;
    }

    /**
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private static function cancelError(string $orderId, ?string $status, string $reason): array
    {
        return [
            'level' => 'error',
            'message' => 'Could not cancel another PayU order of a paid payment; check it in the PayU panel.',
            'context' => ['payment_id' => 42, 'payu_order_id' => $orderId, 'payu_status' => $status, 'reason' => $reason],
        ];
    }

    /**
     * @param list<string> $orderIds
     *
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private static function uncheckedError(array $orderIds): array
    {
        return [
            'level' => 'error',
            'message' => 'Other open PayU orders of a paid payment were not checked; check them in the PayU panel.',
            'context' => ['payment_id' => 42, 'payu_order_ids' => $orderIds],
        ];
    }

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     *
     * @return array{NotifyPaymentRequestHandler, PaymentRequestInterface, Payment, PaymentMethod}
     */
    private function handler(
        PaymentSynchronizerInterface $synchronizer,
        string $body,
        string $secondKey = FakePayU::SECOND_KEY,
        ?PaymentMethod $method = null,
        ?Payment $payment = null,
        ?PaymentLockerInterface $locker = null,
        PaymentStateMachine $stateMachine = new PaymentStateMachine(),
        LoggerInterface $logger = new NullLogger(),
        ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
        ?PayUClientInterface $client = null,
    ): array {
        $method ??= self::payuMethod();
        $payment ??= self::paidPayment($method);
        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction(PaymentRequestInterface::ACTION_NOTIFY);
        $paymentRequest->setPayload(['http_request' => [
            'content' => $body,
            'headers' => ['openpayu-signature' => [FakePayU::signatureHeader($body, $secondKey)]],
        ]]);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        $handler = new NotifyPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            new NotificationParser(new SignatureVerifier()),
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            $stateMachine,
            $logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
            $client,
        );

        return [$handler, $paymentRequest, $payment, $method];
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

    private static function paidPayment(PaymentMethod $method): Payment
    {
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setState(PaymentInterface::STATE_COMPLETED);
        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER1', '000000001-42-ORDER1', 1500, 'PLN');
        $details->addOrder('ORDER2', '000000001-42-ORDER2', 1500, 'PLN');
        $details->setCompletedOrderId('ORDER1');
        $details->save();

        return $payment;
    }

    private static function recordRefund(Payment $payment): void
    {
        $details = PaymentDetails::of($payment);
        $details->recordRefund('r-1', '5000000001', 'PENDING', 1500, 'PLN');
        $details->save();
    }

    private static function processingRequest(Payment $payment, PaymentMethod $method, string $action, ?string $orderId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState(PaymentRequestInterface::STATE_PROCESSING);
        if (null !== $orderId) {
            $request->setResponseData(['order_id' => $orderId]);
        }

        return $request;
    }

    private static function orderBody(string $orderId): string
    {
        return json_encode(['order' => ['orderId' => $orderId, 'extOrderId' => '000000001-42-' . $orderId, 'status' => 'COMPLETED']], JSON_THROW_ON_ERROR);
    }

    private static function refundBody(string $orderId, string $refundId, string $status, int $amount): string
    {
        return json_encode([
            'orderId' => $orderId,
            'extOrderId' => '000000001-42-' . $orderId,
            'refund' => ['refundId' => $refundId, 'extRefundId' => 'r-1', 'amount' => (string) $amount, 'currencyCode' => 'PLN', 'status' => $status],
        ], JSON_THROW_ON_ERROR);
    }
}
