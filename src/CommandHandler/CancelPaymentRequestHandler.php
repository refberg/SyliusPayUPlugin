<?php

declare(strict_types=1);

namespace Refberg\SyliusPayUPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUException;
use Refberg\SyliusPayUPlugin\Api\Model\PayUOrder;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPayUPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use function implode;
use function sprintf;

/**
 * Cancels every PayU order of the payment that may still be paid, after the payment
 * was cancelled in Sylius (e.g. by an administrator). Without it the customer could still
 * pay a cancelled order. PayU answers the cancel of a COMPLETED order with success too,
 * so the order is read back to find out whether it was really canceled.
 */
final readonly class CancelPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /**
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PayUClientInterface $client,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ) {
    }

    public function __invoke(CancelPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        if (PaymentRequestInterface::STATE_NEW !== $paymentRequest->getState()) {
            return;
        }

        $payment = self::corePayment($paymentRequest);

        $method = $paymentRequest->getMethod();

        try {
            $credentials = $this->credentialsResolver->resolve($method);
        } catch (InvalidConfigurationException $exception) {
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $this->paymentLocker->lock($payment);
        if (PaymentInterface::STATE_CANCELLED !== $payment->getState()) {
            $this->failRequest($paymentRequest, sprintf('Payment in state "%s" cannot be cancelled.', (string) $payment->getState()));

            return;
        }

        $details = PaymentDetails::of($payment);

        $canceled = [];
        $unconfirmed = [];
        $errors = [];
        foreach ($details->getOpenOrderIds() as $orderId) {
            try {
                $orderMethod = $this->orderMethod($this->paymentMethodRepository, $details, $orderId, $method);
                $orderCredentials = $orderMethod === $method ? $credentials : $this->credentialsResolver->resolve($orderMethod);
                $this->client->cancelOrder($orderCredentials, $orderId);
                $status = $this->client->retrieveOrder($orderCredentials, $orderId)->status;
                if (PayUOrder::STATUS_CANCELED === $status) {
                    $details->recordOrderStatus($orderId, PayUOrder::STATUS_CANCELED);
                    $canceled[] = $orderId;

                    continue;
                }
                if (PayUOrder::STATUS_PENDING === $status) {
                    $details->recordOrderStatus($orderId, PayUOrder::STATUS_PENDING);
                    $unconfirmed[] = $orderId;
                    $this->logUnconfirmedCancel($payment, $orderId);

                    continue;
                }

                $reason = sprintf('PayU order "%s" is "%s" after the cancel request.', $orderId, $status);
            } catch (PayUException|InvalidConfigurationException $exception) {
                $reason = $exception->getMessage();
            }

            $errors[] = $reason;
            $this->logger->error('Could not cancel PayU order; check it in the PayU panel.', [
                'payment_id' => $payment->getId(),
                'payu_order_id' => $orderId,
                'reason' => $reason,
            ]);
        }
        $details->save();

        if ([] !== $errors) {
            $this->failRequest($paymentRequest, implode(' ', $errors));

            return;
        }

        if ([] !== $unconfirmed) {
            $paymentRequest->setResponseData(['canceled_order_ids' => $canceled, 'unconfirmed_order_ids' => $unconfirmed]);
            $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_PROCESS);

            return;
        }

        $this->completeRequest($paymentRequest, ['canceled_order_ids' => $canceled]);
    }
}
