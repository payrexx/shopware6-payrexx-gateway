<?php declare(strict_types=1);

namespace PayrexxPaymentGateway\Subscriber;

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

    public function __construct(ContainerInterface $container,  PayrexxApiService $payrexxApiService)
    {
        $this->container = $container;
        $this->payrexxApiService = $payrexxApiService;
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

            // a payment retry adds a new transaction, the latest one holds the current gateway
            $transaction = $order->getTransactions()->last();

            if (!$transaction) {
                continue;
            }
            $transactionCustomFields = $transaction->getCustomFields();
            if (empty($transactionCustomFields['gateway_id'])) {
                continue;
            }

            $gatewayIds = explode(',', (string) $transactionCustomFields['gateway_id']);
            if (!$payrexxGateway = $this->payrexxApiService->getPayrexxGateway((int) current($gatewayIds), $salesChannelId)) {
                continue;
            }
            if (!$payrexxTransaction = $this->payrexxApiService->getTransactionByGateway($payrexxGateway, $salesChannelId)) {
                continue;
            }

            if ($payrexxTransaction->getStatus() == 'uncaptured') {
                $this->payrexxApiService->captureTransaction($payrexxTransaction->getId(), $salesChannelId);
            }
        }
    }
}
