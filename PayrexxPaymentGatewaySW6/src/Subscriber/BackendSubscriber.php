<?php declare(strict_types=1);

namespace PayrexxPaymentGateway\Subscriber;

use PayrexxPaymentGateway\Handler\PaymentHandler;
use PayrexxPaymentGateway\Handler\TransactionHandler;
use PayrexxPaymentGateway\Service\PayrexxApiService;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepositoryInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InconsistentCriteriaIdsException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Checkout\Order\OrderEvents;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

class BackendSubscriber implements EventSubscriberInterface
{
    private ContainerInterface $container;
    private PayrexxApiService $payrexxApiService;
    private TransactionHandler $transactionHandler;

    public function __construct(
        ContainerInterface $container,
        PayrexxApiService $payrexxApiService,
        TransactionHandler $transactionHandler
    ) {
        $this->container = $container;
        $this->payrexxApiService = $payrexxApiService;
        $this->transactionHandler = $transactionHandler;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            OrderEvents::ORDER_DELIVERY_WRITTEN_EVENT => 'onUpdateOrder'
        ];
    }

    public function onUpdateOrder(EntityWrittenEvent $event): void
    {
        $context = $event->getContext();
        foreach ($event->getWriteResults() as $writeResult) {

            $payload = $writeResult->getPayload();

            if (!isset($payload['id'])) {
                continue;
            }

            /** @var EntityRepositoryInterface $stateRepository */
            $deliveryRepository = $this->container->get('order_delivery.repository');
            try {
                $deliveryCriteria = (new Criteria([$payload['id']]))
                    ->addAssociation('order')
                    ->addAssociation('stateMachineState');
                $deliveryResult = $deliveryRepository->search($deliveryCriteria, $context);
            } catch (InconsistentCriteriaIdsException $e) {
            }

            /** @var OrderDeliveryEntity|null $deliveryInfo */
            $deliveryInfo =  $deliveryResult->first();
            if (!($deliveryInfo instanceof OrderDeliveryEntity)) {
                continue;
            }

            $deliveryState = $deliveryInfo->getStateMachineState();

            if(!$deliveryState || $deliveryState->getTechnicalName() !== 'shipped') {
                continue;
            }

            /** @var EntityRepositoryInterface $orderRepo */
            $orderRepo = $this->container->get('order.repository');
            $orderCriteria = (new Criteria([$deliveryInfo->getOrderId()]))->addAssociation('transactions.paymentMethod');
            $orderCriteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));
            /** @var EntitySearchResult $orderR */
            $orderResult = $orderRepo->search($orderCriteria, $context);

            /** @var OrderEntity|null $order */
            $order = $orderResult->first();
            if (!($order instanceof OrderEntity)) {
                continue;
            }
            $salesChannelId = $order->getSalesChannelId();

            // the latest transaction holds the payment method the order is paid with
            $latestTransaction = $order->getTransactions()->last();
            if ($latestTransaction?->getPaymentMethod()?->getHandlerIdentifier() !== PaymentHandler::class) {
                continue;
            }

            // a payment retry adds a gateway or a transaction, the reservation can be on any of them
            $gatewayIds = [];
            foreach ($order->getTransactions() as $transaction) {
                $savedGatewayIds = (string) ($transaction->getCustomFields()['gateway_id'] ?? '');
                array_push($gatewayIds, ...array_filter(explode(',', $savedGatewayIds)));
            }
            if (!$gatewayIds) {
                continue;
            }

            $reservation = $this->payrexxApiService->getCapturableReservation($gatewayIds, $salesChannelId);
            if (!$reservation) {
                continue;
            }

            // the webhook of the capture has to set the latest transaction to paid, Shopware takes the state from it
            $this->transactionHandler->moveGatewayId(
                $context,
                $order->getTransactions(),
                $latestTransaction,
                $reservation['gatewayId']
            );
            $this->payrexxApiService->captureTransaction($reservation['transactionId'], $salesChannelId);
        }
    }
}
