<?php

declare(strict_types=1);

/**
 * PP-23511 - Setting a delivery to shipped captures the reservation of the order, on whichever gateway it is, and
 * never a second payment. Drives the REAL BackendSubscriber, PayrexxApiService and TransactionHandler with stubs for
 * Shopware and the API.
 *
 * Run:
 *   php tests/CaptureOnShippingTest.php
 */

namespace Psr\Log {
    interface LoggerInterface {}
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Symfony\Component\DependencyInjection {
    interface ContainerInterface {}
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository
    {
        public function __construct(private ?object $entity = null) {}
        public function search($criteria, $context) { return $this; }
        public function first() { return $this->entity; }
        public function upsert(array $rows, $context) { foreach ($rows as $row) { \PxOrderTransaction::$saved[$row['id']]->save($row['customFields']); } }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria
    {
        public function __construct(array $ids = []) {}
        public function addAssociation($name) { return $this; }
        public function getAssociation($name) { return $this; }
        public function addSorting($sorting) { return $this; }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting
    {
        public function __construct(string $field) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Event {
    class EntityWrittenEvent
    {
        public function getContext() { return new \Shopware\Core\Framework\Context(); }
        public function getWriteResults() { return [new class { public function getPayload() { return ['id' => 'delivery']; } }]; }
    }
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderDelivery {
    class OrderDeliveryEntity
    {
        public function __construct(private string $state) {}
        public function getStateMachineState() { return $this; }
        public function getTechnicalName() { return $this->state; }
        public function getOrderId() { return 'order'; }
    }
}

namespace Shopware\Core\Framework {
    class Context {}
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderTransaction {
    class OrderTransactionEntity {}
    class OrderTransactionStateHandler {}
}

namespace Shopware\Core\Checkout\Order {
    class OrderEntity
    {
        public function __construct(private object $transactions) {}
        public function getSalesChannelId() { return 'channel'; }
        public function getTransactions() { return $this->transactions; }
    }
}

namespace Payrexx {
    class PayrexxException extends \Exception {}

    class Payrexx
    {
        public static array $gateways = [];
        public static array $captured = [];

        public function getOne($model)
        {
            if ($model instanceof Models\Request\Transaction) {
                $response = new Models\Response\Transaction();
                $response->setId($model->getId());
                foreach (array_merge(...array_filter(self::$gateways, 'is_array')) as $transaction) {
                    $transaction['id'] !== $model->getId() || $response->setStatus($transaction['status']);
                }
                return $response;
            }
            $gateway = self::$gateways[$model->getId()] ?? 404;
            if (is_int($gateway)) {
                throw new PayrexxException('API error', $gateway);
            }
            $response = new Models\Response\Gateway();
            $response->setStatus(in_array(end($gateway)['status'] ?? '', ['confirmed', 'uncaptured'], true) ? 'confirmed' : 'waiting');
            $response->setInvoices($gateway ? [['transactions' => $gateway]] : []);
            return $response;
        }

        public function capture($model)
        {
            self::$captured[] = $model->getId();
        }
    }
}

namespace {
    use Payrexx\Payrexx;
    use PayrexxPaymentGateway\Handler\PaymentHandler;
    use PayrexxPaymentGateway\Handler\TransactionHandler;
    use PayrexxPaymentGateway\Service\ConfigService;
    use PayrexxPaymentGateway\Service\PayrexxApiService;
    use PayrexxPaymentGateway\Subscriber\BackendSubscriber;
    use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
    use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
    use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
    use Shopware\Core\Checkout\Order\OrderEntity;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
    use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;

    $plugin = __DIR__ . '/../PayrexxPaymentGatewaySW6';
    foreach (['Base', 'Request/Gateway', 'Request/Transaction', 'Response/Gateway', 'Response/Transaction'] as $model) {
        require $plugin . '/vendor/payrexx/payrexx/lib/Payrexx/Models/' . $model . '.php';
    }
    require $plugin . '/src/Service/ConfigService.php';
    require $plugin . '/src/Service/PayrexxApiService.php';
    require $plugin . '/src/Handler/TransactionHandler.php';
    require $plugin . '/src/Subscriber/BackendSubscriber.php';

    class PxConfig extends ConfigService
    {
        public function __construct() {}
        public function getPluginConfiguration(string $requestSalesChannelId): array
        {
            return ['platform' => 'example.test', 'instanceName' => 'shop', 'apiKey' => 'key'];
        }
    }

    class PxLogger implements \Psr\Log\LoggerInterface
    {
        public int $errors = 0;
        public function error($message, array $context = []) { $this->errors++; }
    }

    class PxOrderTransaction extends OrderTransactionEntity
    {
        public static array $saved = [];
        public function __construct(private ?string $gatewayIds, private string $handler = PaymentHandler::class) { self::$saved[$this->getId()] = $this; }
        public function getId(): string { return 'id' . spl_object_id($this); }
        public function save(array $customFields) { $this->gatewayIds = $customFields['gateway_id']; }
        public function getCustomFields() { return $this->gatewayIds === null ? null : ['gateway_id' => $this->gatewayIds]; }
        public function getPaymentMethod() { return $this; }
        public function getHandlerIdentifier() { return $this->handler; }
    }

    class PxCollection extends \ArrayIterator
    {
        public function last() { $all = $this->getArrayCopy(); return end($all) ?: null; }
    }

    class PxContainer implements \Symfony\Component\DependencyInjection\ContainerInterface
    {
        public function __construct(private array $entities) {}
        public function get(string $id) { return new EntityRepository($this->entities[$id]); }
    }

    /** Ships the order $times times, returns the captured transaction ids and the number of logged errors. */
    function ship(array $gateways, array $orderTransactions, string $state = 'shipped', int $times = 1): array
    {
        Payrexx::$gateways = $gateways;
        Payrexx::$captured = [];
        $logger = new PxLogger();
        $container = new PxContainer([
            'order_delivery.repository' => new OrderDeliveryEntity($state),
            'order_transaction.repository' => null,
            'order.repository' => new OrderEntity(new PxCollection($orderTransactions)),
        ]);
        $service = new PayrexxApiService(new EntityRepository(), $logger, new PxConfig());
        for ($i = 0; $i < $times; $i++) {
            (new BackendSubscriber($container, $service, new TransactionHandler(new OrderTransactionStateHandler(), $container, $logger)))->onUpdateOrder(new EntityWrittenEvent());
            foreach (Payrexx::$gateways as &$gateway) {
                foreach (is_array($gateway) ? array_keys($gateway) : [] as $key) {
                    if (in_array($gateway[$key]['id'], Payrexx::$captured, true)) {
                        $gateway[$key]['status'] = 'confirmed';
                    }
                }
            }
            unset($gateway);
        }
        return [Payrexx::$captured, $logger->errors];
    }

    function tx(int $id, string $status): array
    {
        return ['id' => $id, 'status' => $status];
    }

    $passed = $failed = 0;
    function test(string $name, array $expected, array $actual): void
    {
        global $passed, $failed;
        $actual === $expected ? $passed++ : $failed++;
        echo ($actual === $expected ? '  PASS  ' : '  FAIL  ') . $name . "\n";
        if ($actual !== $expected) {
            echo '        -> expected ' . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
        }
    }

    $retry = [new PxOrderTransaction('2,1')];

    test('single payment => captured once', [[11], 0], ship([1 => [tx(11, 'uncaptured')]], [new PxOrderTransaction('1')], 'shipped', 3));
    test('retry after a failed attempt => captured', [[21], 0], ship([1 => [tx(11, 'declined')], 2 => [tx(21, 'uncaptured')]], $retry));
    test('abandoned retry with the same method => captured', [[11], 0], ship([1 => [tx(11, 'uncaptured')], 2 => []], $retry));
    test('abandoned retry with another Payrexx method => captured', [[11], 0], ship(
        [1 => [tx(11, 'uncaptured')], 2 => []],
        [new PxOrderTransaction('1'), new PxOrderTransaction('2')]
    ));
    test('retry without a gateway => captured', [[11], 0], ship(
        [1 => [tx(11, 'uncaptured')]],
        [new PxOrderTransaction('1'), new PxOrderTransaction(null)]
    ));
    test('two reservations => only the newest, once', [[21], 2], ship(
        [1 => [tx(11, 'uncaptured')], 2 => [tx(21, 'uncaptured')]], $retry, 'shipped', 3
    ));
    test('failed attempt after the reservation on one gateway => captured', [[11], 0], ship(
        [1 => [tx(11, 'uncaptured'), tx(12, 'declined')]], [new PxOrderTransaction('1')]
    ));
    test('refunded payment and a new reservation => captured', [[21], 0], ship(
        [1 => [tx(11, 'refunded')], 2 => [tx(21, 'uncaptured')]], $retry
    ));
    foreach (['confirmed', 'partially-refunded', 'refund_pending', 'disputed', 'chargeback'] as $status) {
        test("$status payment, nothing reserved => nothing captured", [[], 0], ship([1 => [tx(11, $status)], 2 => []], $retry));
        test("$status payment and a reservation => nothing captured, logged", [[], 1], ship(
            [1 => [tx(11, $status)], 2 => [tx(21, 'uncaptured')]], $retry
        ));
    }
    foreach (['cancelled', 'expired', 'waiting'] as $status) {
        test("$status payment => nothing captured", [[], 0], ship([1 => [tx(11, $status)], 2 => []], $retry));
    }
    test('partially shipped => nothing captured', [[], 0], ship([1 => [tx(11, 'uncaptured')]], [new PxOrderTransaction('1')], 'shipped_partially'));
    test('paid with a method of another plugin => nothing captured', [[], 0], ship(
        [1 => [tx(11, 'uncaptured')]],
        [new PxOrderTransaction('1'), new PxOrderTransaction(null, 'OtherHandler')]
    ));
    test('order without a gateway => nothing captured', [[], 0], ship([], [new PxOrderTransaction(null)]));
    test('gateway deleted at Payrexx => the other one is captured', [[11], 0], ship([1 => [tx(11, 'uncaptured')], 2 => 404], $retry));
    test('gateway not reachable => nothing captured, logged', [[], 1], ship([1 => [tx(11, 'uncaptured')], 2 => 503], $retry));
    test('no connection => nothing captured, logged', [[], 1], ship([1 => 0, 2 => 0], $retry));

    // The webhook sets the order transaction with the gateway to paid, Shopware takes the state from the latest one
    $gatewayIds = fn(array $transactions) => array_map(fn($transaction) => $transaction->getCustomFields()['gateway_id'] ?? null, $transactions);
    $other = [new PxOrderTransaction('1'), new PxOrderTransaction('3,2')];
    ship([1 => [tx(11, 'uncaptured')], 2 => [], 3 => []], $other, 'shipped', 3);
    test('reservation of an older order transaction => moved to the latest', ['', '3,2,1'], $gatewayIds($other));
    $noGateway = [new PxOrderTransaction('2,1'), new PxOrderTransaction(null)];
    ship([1 => [tx(11, 'uncaptured')], 2 => []], $noGateway);
    test('latest order transaction without a gateway => only the reservation is moved', ['2', '1'], $gatewayIds($noGateway));
    $both = [new PxOrderTransaction('1'), new PxOrderTransaction('2')];
    ship([1 => [tx(11, 'uncaptured')], 2 => [tx(21, 'uncaptured')]], $both);
    test('reservation of the latest order transaction => nothing moved', ['1', '2'], $gatewayIds($both));
    $paid = [new PxOrderTransaction('1'), new PxOrderTransaction('2')];
    ship([1 => [tx(11, 'uncaptured')], 2 => [tx(21, 'confirmed')]], $paid);
    test('nothing to capture => nothing moved', ['1', '2'], $gatewayIds($paid));

    echo "\n$passed passed, $failed failed\n";
    exit($failed > 0 ? 1 : 0);
}
