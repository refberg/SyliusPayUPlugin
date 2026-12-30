# Changelog

## Unreleased

## 1.1.3 (2026-12-30)

### Fixed

- The status check continues with the older open PayU orders of the payment when reading a newer one fails with an API error; before, a paid older order waited for its notification.
- A PayU order that is still `PENDING` right after PayU accepted its cancellation is logged as a warning, not an error, because PayU may confirm the cancellation a few seconds later. When a payment is cancelled in Sylius, the cancel payment request of such an order stays `processing` (unless cancelling another PayU order of the payment failed), and a later notification or status check marks it as `completed` (PayU order `CANCELED`) or `failed` (`COMPLETED`); if the payment amount or currency has changed since the PayU order was created, it stays `processing` and an error is logged. In 1.1.2 it was marked as failed at once.

## 1.1.2 (2026-12-22)

### Changed

- New optional last constructor arguments: `StatusPaymentRequestHandler` (`PayUClientInterface`) and `NotifyPaymentRequestHandler` (`PaymentMethodRepositoryInterface`, `PayUClientInterface`); without the client the other open PayU orders are not cancelled.

### Fixed

- A `status` payment request created through the API with a different payment method than the one that created the paid PayU order completes the payment and restores the paid method also when the customer had switched the order to another payment method. In 1.1.1 the API answered with HTTP 422 and the payment stayed `new`. The customer's return to the shop was not affected.
- When a PayU order completes the payment, the plugin asks PayU to cancel the other open PayU orders of that payment (at most the three newest) and reads their status again, to reduce the risk that the customer pays twice. In 1.1.1, when the payment had two open PayU orders (after a payment method switch or two capture requests through the API) and one was paid, the other could still be paid and nothing was logged about it. A PayU error does not block the paid payment and is logged as an error.

## 1.1.1 (2026-12-21)

### Changed

- Requires `sylius/sylius` 2.2.12+ or 2.3.2+ (1.1.0 required 2.2.15+ or 2.3.5+). Use the latest 2.2.x or 2.3.x release: releases before 2.2.13 and 2.3.3 lack the fixes for the Sylius security advisories GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18, releases before 2.2.15 and 2.3.5 lack the fix for GHSA-rqvj-fxpc-7jc4 of 2026-12-17, and Composer refuses to install them unless its security blocking is disabled.

## 1.1.0 (2026-12-21)

### Added

- Support for applications without the Sylius shop (`SyliusShopBundle`) or the admin panel (`SyliusAdminBundle`, `SyliusTwigHooksBundle`). Without the shop, the application must import the payment notification route `@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml`.
- Service interfaces, which are also the service IDs, for decoration: `Notification\NotificationParserInterface`, `Order\ExtOrderIdGeneratorInterface`, `Order\PayUOrderValidatorInterface`, `Payment\PaymentStateApplierInterface` and `Payment\PaymentSynchronizerInterface` (namespace `Refberg\SyliusPayUPlugin`). The `RESULT_*` constants are defined in `PaymentStateApplierInterface` and `PaymentSynchronizerInterface`.
- When Sylius cancels the capture payment request of a PayU order that is still `NEW` (e.g. the customer switched the payment method), the plugin asks PayU to cancel that order. The result is only logged.
- `Api\PayURefundReaderInterface` (service ID of the same name, implemented by `PayUClient`) that reads the refunds of a PayU order, and `PaymentSynchronizerInterface::retrieveRefund()`. `PayUClientInterface` is unchanged; a decorator of it does not affect refund reads.
- Constants for the gateway configuration keys (`PayUGateway::CONFIG_*`) and the final refund statuses (`RefundCreated::STATUS_FINALIZED`, `RefundCreated::STATUS_CANCELED`, `RefundCreated::isFinalStatus()`).

### Changed

- PayU orders `PENDING` and `WAITING_FOR_CONFIRMATION` move a `new` payment that still uses a PayU method to `processing` (1.0.0 left it `new`), so while PayU processes the payment Sylius blocks changing the payment method in the shop and through the API (`PATCH` of the payment), and the shop **Pay** leads to the thank-you page. The applier returns the new result `PaymentStateApplierInterface::RESULT_PROCESSING`.
- A PayU order paid after the Sylius payment was already completed by another order, failed or cancelled is logged as `critical` instead of `error`. The warning names in the payment details are unchanged.
- New optional last constructor arguments: `PaymentStateApplier` (`CredentialsResolverInterface`), `NotifyPaymentRequestHandler` and `StatusPaymentRequestHandler` (`PaymentRequestRepositoryInterface`), `PaymentSynchronizer` (`PayURefundReaderInterface`; without it no refund notification is accepted), `PaymentTransitionListener` (`EntityManagerInterface`; without it the stored payment state is not checked), `StatusPaymentRequestHandler` and `CancelPaymentRequestHandler` (`PaymentMethodRepositoryInterface`; without it every PayU order is checked and cancelled with the method of the payment request).
- `PaymentDetails::addOrder()` has a new optional last argument `?string $methodCode`, stored as `method_code` of the PayU order and read by `PaymentDetails::getOrderMethodCode()`.
- Requires `sylius/sylius` 2.2.15+ or 2.3.5+, the first versions with the fixes for the Sylius security advisories GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17 (Composer refuses to install the vulnerable versions).
- Conflicts with `api-platform/metadata` 5.1+, which every API Platform 5.1 component requires: API Platform 5.1 (released 2026-12-19) is not supported yet. With Sylius 2.3.5 the `ApiPlatform\Metadata\UriVariablesFromIriInterface` alias of API Platform 5.1 points to the Sylius `IriConverter`, which does not implement that interface, and with Sylius 2.3.6 a mix of `api-platform/metadata` 5.1 with `api-platform/symfony` 5.0 makes the alias point to a class that does not implement it; in both cases the service container is invalid (`lint:container` fails).

### Deprecated

- Service IDs `Refberg\SyliusPayUPlugin\Notification\NotificationParser`, `Refberg\SyliusPayUPlugin\Order\ExtOrderIdGenerator`, `Refberg\SyliusPayUPlugin\Order\PayUOrderValidator`, `Refberg\SyliusPayUPlugin\Payment\PaymentStateApplier` and `Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizer`; use the corresponding interfaces. The old IDs are aliases and will be removed in 2.0.
- `Api\Model\PayUOrder::isFinal()` and `Payment\PaymentDetails::findOrderIdByExtOrderId()`, unused by the plugin; they will be removed in 2.0. Use `PayUOrder::isFinalStatus()` instead of `isFinal()`.

### Fixed

- Refund and cancel payment requests reach PayU only for a payment that is already refunded or cancelled in Sylius.
- A refund from the admin panel after a partial refund in the PayU panel requests the remaining amount; when panel refunds already cover the payment, PayU is not called.
- A payment whose method was changed after the redirect to PayU is completed by the PayU notification or a status check (the customer's return from PayU or the `status` payment request through the API) with the PayU method restored and the `paid_with_previous_payment_method` warning, so refunds from Sylius reach PayU.
- The capture payment request is completed or failed when the notification or the status check finds its PayU order completed or canceled (the status check also closes capture requests left processing for PayU orders that were already finished), so paying again after a canceled PayU order creates a new PayU order instead of reusing the dead redirect URL.
- A canceled PayU order no longer fails a payment that was switched to a payment method outside PayU.
- Capture checks the payment state after acquiring the payment lock, so a payment completed in the meantime gets no new PayU order.
- A notification is answered with HTTP 5xx, so PayU retries it, when the PayU API rejects the plugin credentials (HTTP 401/403).
- A refund made in the PayU panel that is finalized after a PENDING notification marks the payment as refunded once finalized refunds cover it.
- Refund notifications no longer trust the notification body: after the signature check, the refund status, amount and currency are read from the PayU API (`GET /api/v2_1/orders/{orderId}/refunds`). A refund that the API does not list for the order in the payment currency fails the notification payment request without changing the payment, and so does a refund notification without `refundId` (1.0.0 completed it without changes). When the notification reports a final refund status that the API does not show yet, the endpoint answers with HTTP 5xx, so PayU retries it, and nothing changes. A refund made in the PayU panel that is larger than the payment is ignored.
- The cancel payment request completes only when PayU reports the order as `CANCELED` after the cancel call; PayU answers the cancel of a paid order with success, which the plugin used to record as canceled.
- Cancelling a PayU payment in Sylius while a PayU notification changes the same payment no longer overwrites the state written by the notification (e.g. a paid payment saved as `cancelled`, with no PayU order cancelled and no warning). The transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API) and nothing is saved. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch cancelled before the conflict may already be saved, the others (including the conflicting order) are not, and the next run finishes them. Only a paid (COMPLETED) payment protects the order from that run: with a payment that is only `processing` (PENDING) the order stays in `awaiting_payment`, so the next run cancels it together with its PayU order. A refund in Sylius racing the notification of a full refund made in the PayU panel may now fail the same way (HTTP 409) instead of completing without calling PayU; the payment stays `refunded` either way.
- The status check (the customer's return from PayU or the `status` payment request through the API) and the cancellation read and cancel each PayU order with the credentials of the PayU method that created it, and a paid order restores that method on the payment. Before, the method of the payment request was used for all orders of the payment, so after a switch between two PayU methods a paid order of the first method was not completed (another POS) or was completed without restoring its method and without the `paid_with_previous_payment_method` warning (the same POS), and the cancellation could not reach it. PayU orders created before this version do not store their method, and orders whose method was deleted, are handled as before. An order whose method is no longer a configured PayU method is skipped by the status check with a warning in the log, and is not cancelled by the cancellation, which logs an error and fails.

### Removed

- `Refberg\SyliusPayUPlugin\DependencyInjection\Compiler\RemoveShopServicesPass`; shop services are registered only when `SyliusShopBundle` is enabled.
- `config/twig_hooks/admin.yaml`; the admin Twig hooks are registered by the plugin extension when `SyliusTwigHooksBundle` is enabled.

## 1.0.0 (2026-11-02)

First release.

- PayU REST API v2.1 gateway (`refberg_payu`) built on Sylius Payment Requests, without Payum.
- Shop and API checkout with redirect to the PayU payment page.
- Status check after the customer returns, based on the PayU API.
- Signed notification endpoint with order, amount, currency and POS checks; idempotent and order-independent.
- Full refunds from the admin panel.
- Cancelling a payment in Sylius cancels open PayU orders.
- Refunds made in the PayU panel are recorded; a full refund marks the payment as refunded.
- Support for Sylius 2.2 and 2.3, PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x (tested on 8.1).
