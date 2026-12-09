<?php
declare(strict_types=1);

namespace ISP\Lanyard\Payment;

use ISP\Lanyard\Domain\Model\PaymentStatus;
use Neos\Flow\Annotations as Flow;
use Psr\Http\Message\ServerRequestInterface;
use VRPayment\Sdk\ApiException;
use VRPayment\Sdk\Configuration;
use VRPayment\Sdk\Model\LineItemCreate;
use VRPayment\Sdk\Model\LineItemType;
use VRPayment\Sdk\Model\Refund;
use VRPayment\Sdk\Model\RefundCreate;
use VRPayment\Sdk\Model\RefundState;
use VRPayment\Sdk\Model\RefundType;
use VRPayment\Sdk\Model\Transaction;
use VRPayment\Sdk\Model\TransactionCompletionBehavior;
use VRPayment\Sdk\Model\TransactionCreate;
use VRPayment\Sdk\Model\TransactionEnvironmentSelectionStrategy;
use VRPayment\Sdk\Model\TransactionState;
use VRPayment\Sdk\Service\RefundsService;
use VRPayment\Sdk\Service\TransactionsService;
use VRPayment\Sdk\Service\WebhookEncryptionKeysService;

/**
 * VR Payment über die Zahlungsseite des Anbieters, mit dem offiziellen
 * SDK vrpayment/sdk.
 *
 * - Sofort abbuchen (COMPLETE_IMMEDIATELY). "Bezahlt" erst bei FULFILL:
 *   VR Payment hat die Zahlung dann auch auf Betrug geprüft.
 * - Die Kennung der Transaktion ist Vorgang und Zahlung zugleich.
 * - Die Buchungsnummer geht als merchantReference mit.
 * - VR Payment signiert die Rückkehr nicht. Das Gateway hängt deshalb
 *   ein eigenes Geheimnis an die Rückkehr-URL und prüft es.
 * - Webhooks (Listener auf "Transaction") prüft das SDK über
 *   X-Signature. Ihre Adresse steht im Portal, nicht je Transaktion.
 *
 * Zugangsdaten in ISP.Lanyard.payment.gateways.vrpayment. Ohne
 * vollständige Zugangsdaten ist das Gateway nicht verfügbar, die
 * Zahlungsart erscheint dann nicht im Formular.
 */
#[Flow\Scope('singleton')]
class VrPaymentGateway implements PaymentGatewayInterface
{
    protected const REQUIRED_SETTINGS = ['spaceId', 'userId', 'authenticationKey'];

    /**
     * Name des Parameters mit dem Rückkehr-Geheimnis
     */
    protected const RETURN_SECRET_PARAMETER = 'vrp';

    #[Flow\InjectConfiguration(path: 'payment.gateways.vrpayment', package: 'ISP.Lanyard')]
    protected array $settings = [];

    protected ?Configuration $configuration = null;

    public function isAvailable(): bool
    {
        foreach (self::REQUIRED_SETTINGS as $key) {
            if (trim((string)($this->settings[$key] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function startPayment(PaymentRequest $request): PaymentSession
    {
        $returnSecret = bin2hex(random_bytes(16));
        $returnUri = $request->returnUri
            . (str_contains($request->returnUri, '?') ? '&' : '?')
            . self::RETURN_SECRET_PARAMETER . '=' . $returnSecret;

        // Eine Position über den ganzen Betrag: Die Bezahlseite zeigt sie,
        // die Bestellung selbst kennt das Gateway nicht.
        $lineItem = (new LineItemCreate())
            ->setName(mb_substr($request->description, 0, 150))
            ->setUniqueId('tickets')
            ->setSku('tickets')
            ->setType(LineItemType::PRODUCT)
            ->setQuantity(1)
            ->setAmountIncludingTax($this->toDecimal($request->amount));

        $transactionCreate = (new TransactionCreate())
            ->setCurrency($request->currency)
            ->setLanguage($this->locale($request->language))
            ->setLineItems([$lineItem])
            ->setMerchantReference($request->bookingNumber)
            ->setCustomerEmailAddress($request->email)
            // Erfolg und Fehler auf dieselbe Rückkehr: Den Ausgang liest
            // die Rückkehrseite beim Anbieter nach.
            ->setSuccessUrl($returnUri)
            ->setFailedUrl($returnUri)
            ->setAutoConfirmationEnabled(true)
            ->setCompletionBehavior(TransactionCompletionBehavior::COMPLETE_IMMEDIATELY);

        $environment = $this->environmentSelectionStrategy();

        if ($environment !== null) {
            $transactionCreate->setEnvironmentSelectionStrategy($environment);
        }

        if (!empty($this->settings['spaceViewId'])) {
            $transactionCreate->setSpaceViewId((int)$this->settings['spaceViewId']);
        }

        if (!empty($this->settings['allowedPaymentMethodConfigurations'])) {
            $transactionCreate->setAllowedPaymentMethodConfigurations(array_map('intval', (array)$this->settings['allowedPaymentMethodConfigurations']));
        }

        try {
            $transactionsService = new TransactionsService($this->configuration());
            $transaction = $transactionsService->postPaymentTransactions($this->spaceId(), $transactionCreate);

            if (!$transaction instanceof Transaction || $transaction->getId() === null) {
                throw new PaymentException('CreateTransaction returned no transaction.', 1765300101);
            }

            $paymentPageUrl = $transactionsService->getPaymentTransactionsIdPaymentPageUrl((int)$transaction->getId(), $this->spaceId());
        } catch (PaymentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw $this->wrap('CreateTransaction', $exception);
        }

        if (!is_string($paymentPageUrl) || $paymentPageUrl === '') {
            throw new PaymentException('No payment page URL for the transaction.', 1765300102);
        }

        return new PaymentSession((string)$transaction->getId(), $paymentPageUrl, $returnSecret);
    }

    public function fetchStatus(string $reference, ?string $transactionId = null): PaymentResult
    {
        try {
            $transaction = (new TransactionsService($this->configuration()))->getPaymentTransactionsId((int)$reference, $this->spaceId());
        } catch (\Throwable $exception) {
            throw $this->wrap('GetTransaction', $exception);
        }

        if (!$transaction instanceof Transaction) {
            throw new PaymentException(sprintf('No transaction "%s".', $reference), 1765300103);
        }

        $completedAmount = $transaction->getCompletedAmount();

        return new PaymentResult(
            $this->mapStatus($transaction),
            (string)$transaction->getId(),
            $completedAmount !== null && $completedAmount > 0 ? $this->toCents((float)$completedAmount) : null
        );
    }

    /**
     * Nur eine Rückkehr mit dem Geheimnis aus startPayment() gehört zu
     * diesem Vorgang.
     */
    public function verifyReturn(ServerRequestInterface $request, ?string $returnSecret): bool
    {
        $given = $request->getQueryParams()[self::RETURN_SECRET_PARAMETER] ?? null;

        return $returnSecret !== null && $returnSecret !== '' && is_string($given) && hash_equals($returnSecret, $given);
    }

    public function parseNotification(ServerRequestInterface $request): array
    {
        $body = $request->getBody();
        $body->rewind();
        $content = $body->getContents();

        $signature = $request->getHeaderLine('X-Signature');

        if ($signature !== '') {
            try {
                $valid = (new WebhookEncryptionKeysService($this->configuration()))->isContentValid($signature, $content);
            } catch (\Throwable $exception) {
                throw new InvalidNotificationException('Webhook signature could not be verified: ' . $exception->getMessage(), 1765300104, $exception);
            }

            if (!$valid) {
                throw new InvalidNotificationException('Invalid webhook signature.', 1765300105);
            }
        } elseif (($this->settings['requireWebhookSignature'] ?? true) !== false) {
            throw new InvalidNotificationException('Webhook without signature.', 1765300106);
        }

        $payload = json_decode($content, true);

        // Fremder Space, Erstattung, Testmeldung …: Erstattungen bucht
        // Lanyard schon beim Auslösen.
        if (!is_array($payload)
            || ($payload['listenerEntityTechnicalName'] ?? '') !== 'Transaction'
            || empty($payload['entityId'])
            || (int)($payload['spaceId'] ?? 0) !== $this->spaceId()
        ) {
            return [];
        }

        return [new PaymentNotification((string)$payload['entityId'], null, (string)$payload['entityId'])];
    }

    public function refund(string $reference, ?string $transactionId, int $amount, string $currency): void
    {
        $refundCreate = (new RefundCreate())
            ->setTransaction((int)($transactionId ?? $reference))
            ->setType(RefundType::MERCHANT_INITIATED_ONLINE)
            // Gleiche externalId, gleiche Erstattung: Ein zweiter Versuch
            // nach einer Zeitüberschreitung erstattet nicht doppelt.
            ->setExternalId('lanyard-refund-' . ($transactionId ?? $reference))
            ->setAmount($this->toDecimal($amount));

        try {
            $refund = (new RefundsService($this->configuration()))->postPaymentRefunds($this->spaceId(), $refundCreate);
        } catch (\Throwable $exception) {
            throw $this->wrap('CreateRefund', $exception);
        }

        if (!$refund instanceof Refund) {
            throw new PaymentException('CreateRefund returned no refund.', 1765300107);
        }

        if ((string)$refund->getState() === RefundState::FAILED) {
            throw new PaymentException(sprintf('Refund %s failed.', (string)$refund->getId()), 1765300108);
        }
    }

    /**
     * FULFILL ist endgültig bezahlt. AUTHORIZED und COMPLETED gehen
     * noch der Betrugsprüfung entgegen, sie können in DECLINE enden.
     */
    protected function mapStatus(Transaction $transaction): string
    {
        switch ((string)$transaction->getState()) {
            case TransactionState::FULFILL:
                $completed = (float)$transaction->getCompletedAmount();
                $refunded = (float)$transaction->getRefundedAmount();

                return $completed > 0 && $refunded >= $completed ? PaymentStatus::REFUNDED : PaymentStatus::PAID;
            case TransactionState::FAILED:
            case TransactionState::DECLINE:
                return PaymentStatus::FAILED;
            case TransactionState::VOIDED:
                return PaymentStatus::CANCELLED;
            default:
                // CREATE, PENDING, CONFIRMED, PROCESSING, AUTHORIZED, COMPLETED
                return PaymentStatus::OPEN;
        }
    }

    protected function locale(string $language): string
    {
        return $language === 'de' ? 'de-DE' : 'en-GB';
    }

    /**
     * test erzwingt die Testumgebung, production die Live-Umgebung, leer
     * gilt die Einstellung des Space.
     *
     * @throws PaymentException Unbekannter Wert – lieber keine Zahlung als
     *     versehentlich eine echte
     */
    protected function environmentSelectionStrategy(): ?string
    {
        return match ((string)($this->settings['environment'] ?? '')) {
            '' => null,
            'test' => TransactionEnvironmentSelectionStrategy::FORCE_TEST_ENVIRONMENT,
            'production' => TransactionEnvironmentSelectionStrategy::FORCE_PRODUCTION_ENVIRONMENT,
            default => throw new PaymentException(sprintf('Unknown VR Payment environment "%s" (test, production or empty).', $this->settings['environment']), 1765300109),
        };
    }

    /**
     * Eigene Konfiguration statt Configuration::getDefaultConfiguration(),
     * die ein globales Singleton ist.
     *
     * @throws PaymentException
     */
    protected function configuration(): Configuration
    {
        if ($this->configuration !== null) {
            return $this->configuration;
        }

        if (!$this->isAvailable()) {
            throw new PaymentException('VR Payment is not configured (ISP.Lanyard.payment.gateways.vrpayment).', 1765300100);
        }

        $configuration = new Configuration((int)$this->settings['userId'], trim((string)$this->settings['authenticationKey']));
        $configuration->setRequestTimeout((int)($this->settings['requestTimeout'] ?? 30));

        return $this->configuration = $configuration;
    }

    protected function spaceId(): int
    {
        return (int)($this->settings['spaceId'] ?? 0);
    }

    protected function toDecimal(int $cents): float
    {
        return round($cents / 100, 2);
    }

    protected function toCents(float $amount): int
    {
        return (int)round($amount * 100);
    }

    /**
     * Fehler des SDK als PaymentException. Aus der Antwort nur Fehlertyp
     * und -text, nie Anfrage oder ganze Antwort – die können Kundendaten
     * enthalten.
     */
    protected function wrap(string $operation, \Throwable $exception): PaymentException
    {
        if ($exception instanceof ApiException) {
            $body = $exception->getResponseBody();
            $error = is_string($body) ? json_decode($body, true) : (is_object($body) ? (array)$body : null);

            return new PaymentException(sprintf(
                '%s failed: HTTP %d, %s %s',
                $operation,
                $exception->getCode(),
                is_array($error) ? (string)($error['type'] ?? '') : '',
                is_array($error) ? (string)($error['message'] ?? '') : ''
            ), 1765300110, $exception);
        }

        return new PaymentException(sprintf('%s failed: %s', $operation, $exception->getMessage()), 1765300111, $exception);
    }
}
