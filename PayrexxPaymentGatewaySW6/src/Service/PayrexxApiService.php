<?php

namespace PayrexxPaymentGateway\Service;

use Payrexx\Communicator;
use Payrexx\Models\Response\Gateway;
use Payrexx\Models\Response\Transaction;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class PayrexxApiService
{
    protected EntityRepository $customerRepository;
    protected LoggerInterface $logger;
    protected ConfigService $configService;

    public function __construct(EntityRepository $customerRepository, LoggerInterface $logger, ConfigService $configService)
    {
        $this->customerRepository = $customerRepository;
        $this->logger = $logger;
        $this->configService = $configService;
    }

    private function getInterface(string $salesChannelId): \Payrexx\Payrexx
    {
        $config = $this->configService->getPluginConfiguration($salesChannelId);
        $platform = !empty($config['platform']) ? $config['platform'] : Communicator::API_URL_BASE_DOMAIN;
        return new \Payrexx\Payrexx($config['instanceName'], $config['apiKey'], '', $platform);
    }

    /**
     * Create a checkout page in Payrexx (Payrexx Gateway)
     */
    public function createPayrexxGateway(
        string $orderNumber,
        float $amount,
        float $averageVatRate,
        string $currency,
        string $paymentMean,
        array $billingAndShippingDetails,
        array $redirectUrl,
        array $basket,
        string $salesChannelId,
        string $purpose,
        array $metaData
    ): ?Gateway  {
        $config = $this->configService->getPluginConfiguration($salesChannelId);
        $lookAndFeelId = !empty($config['lookFeelID']) ? $config['lookFeelID'] : null;

        $payrexx = $this->getInterface($salesChannelId);
        $gateway = new \Payrexx\Models\Request\Gateway();
        $amount = number_format($amount, 2, '.', '');
        $amountInCents = (int) str_replace('.', '', $amount);
        $gateway->setAmount($amountInCents);
        $gateway->setVatRate($averageVatRate);
        $gateway->setCurrency($currency);
        $gateway->setSuccessRedirectUrl($redirectUrl['success']);
        $gateway->setFailedRedirectUrl($redirectUrl['cancel']);
        $gateway->setCancelRedirectUrl($redirectUrl['cancel']);
        $gateway->setSkipResultPage(true);
        $gateway->setLookAndFeelProfile($lookAndFeelId);

        $gateway->setPsp([]);
        $gateway->setPm([$paymentMean]);
        $gateway->setReferenceId($orderNumber);
        $gateway->setValidity(15);

        foreach ($billingAndShippingDetails as $fieldKey => $fieldValue) {
            $gateway->addField($fieldKey, $fieldValue);
        }

        if (!empty($basket)) {
            $gateway->setBasket($basket);
        } else {
            $gateway->setPurpose($purpose);
        }

        if (!empty($metaData)) {
            $payrexx->setHttpHeaders($metaData);
        }
        try {
            return $payrexx->create($gateway);
        } catch (\Payrexx\PayrexxException $e) {
            $this->logger->error($e->getMessage(), [$e]);
        }
        return null;
    }

    public function getPayrexxGateway(int $gatewayId, string $salesChannelId): Gateway|bool
    {
        if (!$gatewayId) {
            return false;
        }
        $payrexx = $this->getInterface($salesChannelId);
        $gateway = new \Payrexx\Models\Request\Gateway();
        $gateway->setId($gatewayId);
        try {
            $payrexxGateway = $payrexx->getOne($gateway);
            return $payrexxGateway;
        } catch (\Payrexx\PayrexxException $e) {
        }
        return false;
    }

    /**
     * Get the reservation to capture as ['transactionId' => int, 'gatewayId' => string]. Returns null if the gateways
     * hold no reservation, if one of them is already captured or if one of them cannot be checked, so an order is never
     * charged twice.
     */
    public function getCapturableReservation(array $gatewayIds, string $salesChannelId): ?array
    {
        $payrexx = $this->getInterface($salesChannelId);
        $reservations = [];
        $capturedId = null;
        foreach ($gatewayIds as $gatewayId) {
            $gateway = new \Payrexx\Models\Request\Gateway();
            $gateway->setId((int) $gatewayId);
            try {
                $payrexxGateway = $payrexx->getOne($gateway);
            } catch (\Payrexx\PayrexxException $e) {
                // a deleted gateway holds no payment
                if ($e->getCode() === 404) {
                    continue;
                }
                $this->logger->error(
                    'Payrexx: no capture on shipping, gateway ' . $gatewayId . ' could not be loaded: ' . $e->getMessage()
                );
                return null;
            }

            foreach ((array) $payrexxGateway->getInvoices() as $invoice) {
                foreach ($invoice['transactions'] ?? [] as $transaction) {
                    switch ($transaction['status'] ?? '') {
                        case Transaction::CONFIRMED:
                        case Transaction::PARTIALLY_REFUNDED:
                        case Transaction::REFUND_PENDING:
                        case Transaction::DISPUTED:
                        case 'chargeback': // the API reports a disputed transaction with this status
                            $capturedId = (int) $transaction['id'];
                            break;
                        case Transaction::UNCAPTURED:
                            $reservations[(int) $transaction['id']] = (string) $gatewayId;
                    }
                }
            }
        }

        if (!$reservations) {
            return null;
        }
        $reservedId = max(array_keys($reservations));
        if ($capturedId) {
            // Shopware writes only errors to the log file by default
            $this->logger->error(
                'Payrexx: no capture on shipping, reservation ' . $reservedId . ' is skipped because transaction '
                . $capturedId . ' of the same order is already captured'
            );
            return null;
        }

        return ['transactionId' => $reservedId, 'gatewayId' => $reservations[$reservedId]];
    }

    /**
     * capture a Transaction
     */
    public function captureTransaction(int $transactionId, string $salesChannelId): void
    {
        if (!$transactionId) {
            return;
        }
        $payrexx = $this->getInterface($salesChannelId);

        $transaction = new \Payrexx\Models\Request\Transaction();
        $transaction->setId($transactionId);

        try {
            $payrexx->capture($transaction);
        } catch (\Payrexx\PayrexxException $e) {
            $this->logger->error($e->getMessage(), [$e]);
        }
    }

    public function getTransactionByGateway(Gateway $payrexxGateway, string $salesChannelId): ?\Payrexx\Models\Response\Transaction
    {
        if (!in_array($payrexxGateway->getStatus(), [Transaction::CONFIRMED, Transaction::WAITING])) {
            return null;
        }
        $invoices = $payrexxGateway->getInvoices();

        if (!$invoices || !$invoice = end($invoices)) {
            return null;
        }

        if (!$transactions = $invoice['transactions']) {
            return null;
        }

        return $this->getPayrexxTransaction(end($transactions)['id'], $salesChannelId);
    }

    public function getPayrexxTransaction(int $payrexxTransactionId, string $salesChannelId): ?\Payrexx\Models\Response\Transaction
    {
        $payrexx = $this->getInterface($salesChannelId);

        $payrexxTransaction = new \Payrexx\Models\Request\Transaction();
        $payrexxTransaction->setId($payrexxTransactionId);

        try {
            $response = $payrexx->getOne($payrexxTransaction);
            return $response;
        } catch(\Payrexx\PayrexxException $e) {
            return null;
        }
    }

    /**
     * Delete the payrexx gateway
     */
    public function deletePayrexxGateway(string $salesChannelId, int $gatewayId): bool
    {
        if (empty($gatewayId)) {
            return true;
        }

        $payrexx = $this->getInterface($salesChannelId);
        $gateway = new \Payrexx\Models\Request\Gateway();
        $gateway->setId($gatewayId);
        try {
            $gateway = $payrexx->getOne($gateway);
        } catch (\Payrexx\PayrexxException $e) {
            // Only a 404 proves the gateway is gone. On any other error it may still be payable, keep its id.
            return $e->getCode() === 404;
        }
        if ($payrexx && $gateway) {
            $transaction = $this->getTransactionByGateway($gateway, $salesChannelId);
            if (!$transaction) {
                try {
                    $payrexx->delete($gateway);
                    return true;
                } catch (\Payrexx\PayrexxException $e) {
                    // no action.
                }
            }

        }
        return false;
    }
}
