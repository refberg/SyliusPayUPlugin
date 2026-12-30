<?php

declare(strict_types=1);

namespace Refberg\SyliusPayUPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUTransportException;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPayUPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_slice;

/**
 * Runs when the customer comes back from PayU (after-pay) or when an API client asks for the status.
 *
 * The state is taken from GET /orders/{orderId}; query parameters of the return URL are ignored.
 */
final readonly class StatusPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentSynchronizerInterface $synchronizer,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
        private ?PayUClientInterface $client = null,
    ) {
    }

    public function __invoke(StatusPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);
        $paid = null;
        $firstError = null;

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
            $this->paymentLocker->lock($payment);

            $details = PaymentDetails::of($payment);
            foreach (array_slice($details->getOpenOrderIds(), 0, 3) as $orderId) {
                $orderMethod = $this->orderMethod($this->paymentMethodRepository, $details, $orderId, $method);

                try {
                    $orderCredentials = $orderMethod === $method ? $credentials : $this->credentialsResolver->resolve($orderMethod);
                } catch (InvalidConfigurationException $exception) {
                    $this->logger->warning('Skipped PayU order status check: the payment method that created the order is not usable.', [
                        'payment_id' => $payment->getId(),
                        'payu_order_id' => $orderId,
                        'reason' => $exception->getMessage(),
                    ]);

                    continue;
                }

                try {
                    if (PaymentStateApplierInterface::RESULT_COMPLETED === $this->synchronizer->synchronize($payment, $orderId, $orderCredentials)) {
                        $paid = [$orderMethod, $orderId];
                    }
                } catch (PayUException $exception) {
                    $firstError ??= $exception;
                    // Every further timeout would keep the payment locked longer.
                    if ($exception instanceof PayUTransportException) {
                        break;
                    }
                }
            }
            $this->closeCaptureRequests($this->paymentRequestRepository, $payment);
            if ($firstError instanceof PayUException) {
                throw $firstError;
            }
        } catch (PayUException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not check PayU order status.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());
            if (null !== $paid) {
                $this->cancelOtherOrders($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
                $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
            }

            return;
        }

        $details = PaymentDetails::of($payment);
        $currentOrderId = $details->getCurrentOrderId();

        $this->completeRequest($paymentRequest, [
            'payment_state' => $payment->getState(),
            'order_id' => $currentOrderId,
            'payu_status' => null !== $currentOrderId ? $details->getOrderStatus($currentOrderId) : null,
        ]);
        if (null !== $paid) {
            $this->cancelOtherOrders($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
            $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
        }
    }

    private function saveRequestAndRestorePaidMethod(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, PaymentMethodInterface $method, string $orderId): void
    {
        if ($payment->getMethod() !== $method) {
            // On a method change Sylius cancels the requests of other methods that are open in the database, so the finished one is saved first.
            $this->paymentRequestRepository?->add($paymentRequest);
        }
        $this->restorePaidMethod($payment, $method, $orderId);
    }
}
