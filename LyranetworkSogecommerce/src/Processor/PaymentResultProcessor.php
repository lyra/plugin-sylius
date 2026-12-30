<?php
/**
 * Copyright © Lyra Network.
 * This file is part of Sogecommerce plugin for Sylius. See COPYING.md for license details.
 *
 * @author    Lyra Network <https://www.lyra.com>
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/mit-license.html The MIT License (MIT)
 */

declare(strict_types=1);

namespace Lyranetwork\Sogecommerce\Processor;

use Lyranetwork\Sogecommerce\Sdk\RestHelper;
use Lyranetwork\Sogecommerce\Sdk\Tools as SogecommerceTools;
use Lyranetwork\Sogecommerce\Sdk\Form\Api as SogecommerceApi;

use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\OrderPaymentTransitions;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\Component\Core\Model\PaymentInterface;

use Symfony\Component\HttpFoundation\Response;

use Psr\Log\LoggerInterface;

/**
 * Processor for handling payment gateway responses and updating payment states.
 *
 * This processor analyzes transaction responses from the Sogecommerce REST API,
 * determines the appropriate payment state transitions, and applies them using
 * the Sylius state machine. Handles various scenarios including successful payments,
 * refunds, partial payments, cancellations, and failures.
 */
final class PaymentResultProcessor {
    /**
     * @param RestHelper $restHelper Helper service for REST API data handling and extraction
     * @param StateMachineInterface $stateMachine Sylius state machine for payment transitions
     * @param LoggerInterface $logger PSR logger for payment processing operations
     */
    public function __construct(
        private RestHelper $restHelper,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Processes a payment result from the Sogecommerce gateway.
     *
     * Analyzes the payment response, extracts transaction details, determines the
     * appropriate state transition based on payment status and operation type, and
     * applies the transition using the state machine. Handles various scenarios:
     * - Successful payments (authorized, completed)
     * - Refunds (full and partial)
     * - Cancellations
     * - Failures
     * - Pending payments
     *
     * @param PaymentInterface $payment The payment entity to process
     */
    public function process($payment): void
    {
        $details = $payment->getDetails();
        if (! isset($details['answer'])) {
            return;
        }

        $answer = json_decode($details['answer'], true);
        if (! is_array($answer) || empty($answer)) {
            return;
        }

        // Get the main transaction from the answer.
        $transaction = $this->getTransaction($answer);

        $transactionData = $this->getTransactionData($answer, $transaction);

        $this->handleAuthorisedDebitModification($payment, $transactionData, $details);

        // Updates transactions information in payment details.
        $this->updateTransactionDetails($details, $answer);

        // Determines the payment state and transition based on transaction data.
        $stateData = $this->nextPaymentState($payment, $transactionData, $details);

        if (isset($stateData['duplicate'])) {
            $details['responseCode'] = Response::HTTP_OK;
            $details['responseMessage'] = SogecommerceApi::getOutputForGateway('payment_ok');
            $payment->setDetails($details);

            return;
        }

        $this->finalizePaymentDetails($details, $stateData);
        $payment->setDetails($details);

        $this->applyPaymentTransition($payment, $stateData['transition'], $payment->getOrder()->getNumber());
    }

    /**
     * Updates transactions information in payment details array.
     *
     * @param array &$details Payment details to update (passed by reference)
     * @param array $answer The payment gateway answer
     * @param array $transaction The main transaction
     */
    private function updateTransactionDetails(array &$details, array $answer): void
    {
        $details['sogecommerce_factory_name'] = SogecommerceTools::FACTORY_NAME;
        $details['transactions'] = isset($details['transactions']) && is_array($details['transactions'])
            ? $details['transactions'] : [];

        $transactions = $this->restHelper->getProperty($answer, 'transactions');

        if (is_array($transactions) && ! empty($transactions)) {
            foreach ($transactions as $trs) {
                $transUuid = $this->restHelper->getProperty($trs, 'uuid');
                $details['transactions'][$transUuid] = $this->restHelper->addTransactionDetails($trs);
            }
        } else {
            $transUuid = $this->restHelper->getProperty($answer, 'uuid');
            $details['transactions'][$transUuid] = $this->restHelper->addTransactionDetails($answer);
        }
    }

    /**
     * Retrieves the main transaction from the answer.
     *
     * @param array $answer The payment gateway answer
     * @return array The main transaction data
     */
    private function getTransaction(array $answer): array
    {
        $transactions = $this->restHelper->getProperty($answer, 'transactions');
        if (is_array($transactions) && ! empty($transactions)) {
            return $transactions[0];
        }

        return $answer;
    }

    /**
     * Extracts relevant transaction data for processing.
     *
     * @param array $answer The payment gateway answer
     * @param array $transaction The main transaction
     * @return array Transaction data including amount, currency, UUID, operation type, and status
     */
    private function getTransactionData(array $answer, array $transaction): array
    {
        $transactionDetails = $this->restHelper->getProperty($transaction, 'transactionDetails');
        $cardDetails = is_array($transactionDetails) ? $this->restHelper->getProperty($transactionDetails, 'cardDetails') : null;
        $effectiveBrand = is_array($cardDetails) ? $this->restHelper->getProperty($cardDetails, 'effectiveBrand') : null;

        return [
            'effectiveBrand' => strtoupper((string) $effectiveBrand),
            'urlCheckSrc' => $this->restHelper->getProperty($answer, 'kr-src'),
            'amount' => $this->restHelper->getProperty($transaction, 'amount'),
            'currency' => $this->restHelper->getProperty($transaction, 'currency'),
            'uuid' => $this->restHelper->getProperty($transaction, 'uuid'),
            'operationType' => $this->restHelper->getProperty($transaction, 'operationType'),
            'detailedStatus' => $this->restHelper->getProperty($transaction, 'detailedStatus'),
            'orderCycle' => $this->restHelper->getProperty($answer, 'orderCycle'),
        ];
    }

    /**
     * Updates the amount of an existing uncaptured debit transaction.
     */
    private function handleAuthorisedDebitModification(PaymentInterface $payment, array $transactionData, array $details): void
    {
        if ($transactionData['operationType'] !== 'DEBIT' || $transactionData['detailedStatus'] !== 'AUTHORISED') {
            return;
        }

        $amount = $transactionData['amount'];
        $validAmount = (is_int($amount) || (is_string($amount) && ctype_digit($amount)))
            ? filter_var($amount, FILTER_VALIDATE_INT) : false;
        if ($validAmount === false || $validAmount <= 0 || $transactionData['currency'] !== $payment->getCurrencyCode()) {
            throw new InvalidTransactionException('Amount/currency mismatch');
        }

        $uuid = $transactionData['uuid'];
        $previous = is_string($uuid) && $uuid !== '' ? ($details['transactions'][$uuid] ?? null) : null;
        if (is_array($previous) && ($previous['sogecommerce_trans_status'] ?? null) === 'CAPTURED') {
            throw new InvalidTransactionException('Cannot modify a captured transaction');
        }

        $paymentAmount = $payment->getAmount();
        if ($validAmount === $paymentAmount) {
            return;
        }

        if ($validAmount > $paymentAmount || ! is_array($previous)
            || ($previous['sogecommerce_operation_type'] ?? null) !== 'DEBIT'
            || ($previous['sogecommerce_trans_status'] ?? null) !== 'AUTHORISED') {
            throw new InvalidTransactionException('Amount/currency mismatch');
        }

        $payment->setAmount($validAmount);
    }

    /**
     * Determines the payment state and transition based on transaction data.
     *
     * @param PaymentInterface $payment The payment being processed
     * @param array $transactionData Transaction data
     * @param array &$details Payment details, including processed credit transactions
     * @return array State data or a duplicate credit indicator
     */
    private function nextPaymentState(PaymentInterface $payment, array $transactionData, array &$details): array
    {
        $detailedStatus = $transactionData['detailedStatus'];

        if (SogecommerceApi::isPendingPayment($detailedStatus) || $this->isWeroAuthorisedPayment($transactionData)) {
            return $this->handlePendingPayment($payment, $transactionData);
        }

        if (SogecommerceApi::isAcceptedPayment($detailedStatus)) {
            return $this->handleAcceptedPayment($payment, $transactionData, $details);
        }

        $isOrderCycleClosed = $transactionData['orderCycle'] === 'CLOSED';
        $isFromMerchBo = $transactionData['urlCheckSrc'] === 'MERCH_BO';

        if ($isOrderCycleClosed || $isFromMerchBo) {
            return $this->handleCanceledOrFailedPayment($payment, $detailedStatus);
        }

        return [
            'transition' => PaymentTransitions::TRANSITION_PROCESS,
            'state' => PaymentInterface::STATE_NEW,
            'message' => '',
        ];
    }

    /**
     * Checks if the transaction is an authorised WERO payment.
     *
     * WERO lifecycle: AUTHORISED (end of payment) => CAPTURE_PENDING => CAPTURED or SUSPENDED (batch IPNs).
     * The AUTHORISED status is not final for WERO, so it must be handled as a pending payment.
     *
     * @param array $transactionData Transaction data
     * @return bool True if the payment is an authorised WERO payment
     */
    private function isWeroAuthorisedPayment(array $transactionData): bool
    {
        return $transactionData['detailedStatus'] === 'AUTHORISED'
            && $transactionData['effectiveBrand'] === SogecommerceTools::WERO_BRAND;
    }

    /**
     * Handles pending payment scenario.
     *
     * @return array State data for pending payment
     */
    private function handlePendingPayment(PaymentInterface $payment, array $transactionData): array
    {
        $amount = $transactionData['amount'];
        $urlCheckSrc = $transactionData['urlCheckSrc'];
        $paymentAmount = $payment->getAmount();

        // Update transaction amount when operation from merchant back office.
        if ($paymentAmount > $amount && $urlCheckSrc === 'MERCH_BO') {
            $payment->setAmount($amount);
        }

        return [
            'transition' => PaymentTransitions::TRANSITION_AUTHORIZE,
            'state' => PaymentInterface::STATE_AUTHORIZED,
            'message' => 'payment_ok',
        ];
    }

    /**
     * Handles accepted payment scenario including refunds and partial payments.
     *
     * @param PaymentInterface $payment The payment being processed
     * @param array $transactionData Transaction data
     * @param array &$details Payment details, including processed credit transactions
     * @return array State data or a duplicate credit indicator
     */
    private function handleAcceptedPayment(PaymentInterface $payment, array $transactionData, array &$details): array
    {
        $amount = $transactionData['amount'];
        $urlCheckSrc = $transactionData['urlCheckSrc'];
        $paymentAmount = $payment->getAmount();

        if ($transactionData['currency'] !== $payment->getCurrencyCode()) {
            throw new InvalidTransactionException('Amount/currency mismatch');
        }

        if ($transactionData['operationType'] === 'CREDIT') {
            return $this->handleAcceptedCredit($payment, $transactionData, $details);
        }

        if ((int) $amount !== $paymentAmount) {
            throw new InvalidTransactionException('Amount/currency mismatch');
        }

        // Update transaction amount from merchant back office.
        if ($paymentAmount > $amount && $urlCheckSrc === 'MERCH_BO') {
            $payment->setAmount($amount);

            $order = $payment->getOrder();
            if ($this->stateMachine->can($order, OrderPaymentTransitions::GRAPH, OrderPaymentTransitions::TRANSITION_PARTIALLY_PAY)) {
                $this->stateMachine->apply($order, OrderPaymentTransitions::GRAPH, OrderPaymentTransitions::TRANSITION_PARTIALLY_PAY);
            } else {
                $this->applyOrderTransition($order, OrderPaymentTransitions::TRANSITION_PARTIALLY_REFUND);
            }
        }

        // Standard accepted payment.
        return [
            'transition' => PaymentTransitions::TRANSITION_COMPLETE,
            'state' => PaymentInterface::STATE_COMPLETED,
            'message' => 'payment_ok',
        ];
    }

    /**
     * Handles accepted full and partial refunds.
     *
     * @param PaymentInterface $payment The payment being refunded
     * @param array $transactionData Transaction data
     * @param array &$details Payment details, including processed credit transactions
     * @return array State data or a duplicate credit indicator
     */
    private function handleAcceptedCredit(PaymentInterface $payment, array $transactionData, array &$details): array
    {
        $amount = $transactionData['amount'];
        $uuid = $transactionData['uuid'];
        $validAmount = (is_int($amount) || (is_string($amount) && ctype_digit($amount)))
            ? filter_var($amount, FILTER_VALIDATE_INT) : false;
        if (! is_string($uuid) || trim($uuid) === '' || $validAmount === false || $validAmount <= 0) {
            throw new InvalidTransactionException('Invalid credit transaction');
        }

        $processedCredits = $details['sogecommerce_processed_credits'] ?? [];
        if (! is_array($processedCredits)) {
            throw new InvalidTransactionException('Invalid processed credit transactions');
        }

        $credit = ['amount' => $validAmount, 'currency' => $transactionData['currency']];
        if (isset($processedCredits[$uuid])) {
            if ($processedCredits[$uuid] !== $credit) {
                throw new InvalidTransactionException('Credit transaction mismatch');
            }

            $this->logger->info("Credit transaction $uuid has already been processed.");

            return ['duplicate' => true];
        }

        $paymentAmount = $payment->getAmount();
        if ($validAmount > $paymentAmount) {
            throw new InvalidTransactionException('Amount/currency mismatch');
        }

        $details['sogecommerce_processed_credits'][$uuid] = $credit;

        if ($paymentAmount === $validAmount) {
            $payment->setAmount($payment->getOrder()->getTotal());

            return [
                'transition' => PaymentTransitions::TRANSITION_REFUND,
                'state' => PaymentInterface::STATE_REFUNDED,
                'message' => 'payment_ok',
            ];
        }

        $payment->setAmount($paymentAmount - $validAmount);
        $this->applyOrderTransition($payment->getOrder(), OrderPaymentTransitions::TRANSITION_PARTIALLY_REFUND);

        return [
            'transition' => PaymentTransitions::TRANSITION_COMPLETE,
            'state' => PaymentInterface::STATE_COMPLETED,
            'message' => 'payment_ok',
        ];
    }

    /**
     * Handles cancelled or failed payment scenario (cancellations and failures).
     *
     * @param PaymentInterface $payment The payment being processed
     * @param string $detailedStatus The detailed payment status
     * @return array State data for cancelled/failed payment
     */
    private function handleCanceledOrFailedPayment(PaymentInterface $payment, string $detailedStatus): array
    {
        if (SogecommerceApi::isCancelledPayment($detailedStatus)) {
            $payment->setAmount($payment->getOrder()->getTotal());

            if ($this->stateMachine->can($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_CANCEL)) {
                if ($payment->getOrder()->getPaymentState() === PaymentInterface::STATE_AUTHORIZED) {
                    $this->applyOrderTransition($payment->getOrder(), OrderPaymentTransitions::TRANSITION_CANCEL);
                }

                return [
                    'transition' => PaymentTransitions::TRANSITION_CANCEL,
                    'state' => PaymentInterface::STATE_CANCELLED,
                    'message' => 'payment_ko',
                ];
            }

            return [
                'transition' => PaymentTransitions::TRANSITION_REFUND,
                'state' => PaymentInterface::STATE_REFUNDED,
                'message' => 'payment_ko',
            ];
        }

        return [
            'transition' => PaymentTransitions::TRANSITION_FAIL,
            'state' => PaymentInterface::STATE_FAILED,
            'message' => 'payment_ko',
        ];
    }

    /**
     * Finalizes payment details with state information.
     *
     * @param array &$details Payment details to update (passed by reference)
     * @param array $stateData State data containing state, message, and transition
     */
    private function finalizePaymentDetails(array &$details, array $stateData): void
    {
        $details['new_status'] = $stateData['state'];
        $details['responseCode'] = Response::HTTP_OK;
        $details['responseMessage'] = SogecommerceApi::getOutputForGateway($stateData['message']);
        $details['refunded'] = $stateData['transition'] === PaymentTransitions::TRANSITION_REFUND;
    }

    /**
     * Applies payment state transition if possible.
     *
     * @param PaymentInterface $payment The payment to transition
     * @param string $transition The transition to apply
     * @param string $orderId The order ID for logging
     */
    private function applyPaymentTransition(PaymentInterface $payment, string $transition, string $orderId): void
    {
        if ($this->stateMachine->can($payment, PaymentTransitions::GRAPH, $transition)) {
            $this->stateMachine->apply($payment, PaymentTransitions::GRAPH, $transition);
            $this->logger->info("Payment status updated successfully for order #$orderId. New status is {$payment->getState()}.");
        }
    }

    /**
     * Applies an order state transition if possible.
     *
     * @param object $order The order to transition
     * @param string $transition The transition to apply
     */
    private function applyOrderTransition(object $order, string $transition): void
    {
        if ($this->stateMachine->can($order, OrderPaymentTransitions::GRAPH, $transition)) {
            $this->stateMachine->apply($order, OrderPaymentTransitions::GRAPH, $transition);
            $this->logger->info("Payment order state updated successfully for order #{$order->getNumber()}. New order state is {$order->getState()}. Order payment state is {$order->getPaymentState()}.");
        }
    }
}