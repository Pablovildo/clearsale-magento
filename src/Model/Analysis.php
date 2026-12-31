<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Csfm\ClearSale\Exception\ApiException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * Ciclo del análisis: retener, enviar, consultar y aplicar la decisión.
 */
class Analysis
{
    public const WAITING = 'waiting';
    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    /** Si ClearSale pudo recibir el pedido o lo confirmó. */
    public const TRIED = 'tried';
    public const ACCEPTED = 'accepted';

    /** Avisa que se aplicó una decisión. Csfm_Payway cobra o anula las autorizaciones. */
    public const EVENT_DECISION = 'csfm_clearsale_decision';

    public const STATUS_ANALYZING = 'csfm_analyzing';
    public const STATUS_REJECTED = 'csfm_rejected';

    /** Esperas entre reintentos de envío, en minutos. */
    private const RETRY_MINUTES = [1, 5, 15, 60, 180, 360, 720];

    /** Reintentos si la falla es de la tienda, por ejemplo de la base, y no de ClearSale. */
    private const LOCAL_RETRIES = 3;

    /** Margen para retener el pedido antes de que el cron lo tome. */
    private const START_SECONDS = 300;

    /** Primeras esperas entre consultas; después, una por hora. */
    private const POLL_MINUTES = [5, 10, 15, 30];
    private const MAX_POLLS = 172; // Unos siete días.

    /** Consultas de un pago sin confirmar: cada dos minutos la primera hora, luego cada diez, unos cuatro días. */
    private const FAST_WAITS = 30;
    private const MAX_WAITS = 600;

    /** Si un proceso se corta durante una tarea, otro la retoma pasado este tiempo. */
    private const TASK_SECONDS = 300;

    /** Veces que se avisa una decisión que otro módulo no pudo aplicar. */
    private const MAX_NOTICES = 12;

    private Config $config;
    private Records $records;
    private Client $client;
    private OrderMapper $mapper;
    private Log $log;
    private EncryptorInterface $encryptor;
    private LockManagerInterface $locks;
    private OrderFactory $orderFactory;
    private OrderResource $orderResource;
    private ManagerInterface $events;

    public function __construct(
        Config $config,
        Records $records,
        Client $client,
        OrderMapper $mapper,
        Log $log,
        EncryptorInterface $encryptor,
        LockManagerInterface $locks,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        ManagerInterface $events
    ) {
        $this->config = $config;
        $this->records = $records;
        $this->client = $client;
        $this->mapper = $mapper;
        $this->log = $log;
        $this->encryptor = $encryptor;
        $this->locks = $locks;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->events = $events;
    }

    /**
     * Anota el pedido en la cola, dentro de la transacción que lo crea: nunca hay un pedido pagado sin análisis.
     *
     * @param string $sessionId SessionID del navegador, o vacío
     * @param array $card Titular y documento
     * @param int $delay Segundos hasta la primera tarea, por si la compra se corta antes de start()
     */
    public function register(Order $order, string $sessionId, array $card, int $delay = 0): void
    {
        $isPaid = $order->getState() !== Order::STATE_PAYMENT_REVIEW;
        $this->records->create([
            'order_id' => (int)$order->getId(),
            'reference' => $this->mapper->reference($order),
            'session_id' => $sessionId !== '' ? $sessionId : $this->uuid(),
            'has_fingerprint' => $sessionId !== '' ? 1 : 0,
            'state' => $isPaid ? self::QUEUED : self::WAITING,
            'next_run' => time() + $delay,
            'card' => array_filter($card) ? $this->encryptor->encrypt(json_encode($card)) : null,
        ]);
    }

    /** Empieza el análisis de un pedido recién cobrado, o espera a que se confirme su pago. */
    public function start(Order $order, string $sessionId, array $card): void
    {
        $orderId = (int)$order->getId();
        $isPaid = $order->getState() !== Order::STATE_PAYMENT_REVIEW;
        try {
            if (!$this->records->find($orderId)) {
                $this->register($order, $sessionId, $card, self::START_SECONDS);
            }
        } catch (\Throwable $e) {
            $this->warnUnrecorded($order, $isPaid);
            throw $e;
        }
        // Se retiene ya: así ningún otro sistema prepara el pedido antes de la decisión.
        if ($isPaid) {
            $this->hold($order);
        }
        $this->records->update($orderId, ['next_run' => time()]);
    }

    /** Sin fila no hay tarea que lo envíe: el comercio se entera por el pedido. */
    private function warnUnrecorded(Order $order, bool $isPaid): void
    {
        if ($isPaid && !$this->config->isPassive((int)$order->getStoreId())) {
            $this->setHeld($order, self::STATUS_ANALYZING);
        }
        $this->save($order, (string)__(
            'ClearSale: el pedido no entró en la cola de análisis. Cuando el pago esté confirmado, usa "Enviar a ClearSale o actualizar".'
        ));
    }

    /** El pago que se esperaba ya está confirmado: retiene el pedido y lo deja listo para enviar. */
    public function paymentConfirmed(int $orderId): void
    {
        $this->locked($orderId, 0, function (array $record) use ($orderId): void {
            // También si la espera ya se había agotado sin enviar nada.
            if ($record['state'] === self::WAITING || ($record['state'] === self::FAILED && !$record['known'])) {
                $this->records->update($orderId, ['state' => self::QUEUED, 'attempt' => 0, 'next_run' => time()]);
                $this->hold($this->load($orderId));
            }
        });
    }

    /** Procesa los pedidos con una tarea pendiente. */
    public function runDue(int $limit = 50): void
    {
        foreach ($this->records->due($limit) as $orderId) {
            $this->locked($orderId, 0, function (array $record) use ($orderId): void {
                if ((int)$record['next_run'] === 0 || (int)$record['next_run'] > time()) {
                    return; // Otro proceso ya la hizo.
                }
                try {
                    $this->records->update($orderId, ['next_run' => time() + self::TASK_SECONDS]);
                    if ($record['state'] === self::WAITING) {
                        $this->awaitPayment($record);
                    } elseif ($record['state'] === self::QUEUED) {
                        $this->submit($record);
                    } else {
                        $this->poll($record);
                    }
                } catch (\Throwable $e) {
                    // Un pedido con problemas no frena a los demás: se retoma en unos minutos.
                    $this->log->error((string)$record['reference'], $e->getMessage());
                }
            });
        }
    }

    /**
     * Acción manual: consulta un pedido enviado, o envía el que falta.
     *
     * @return string Texto para mostrar
     */
    public function sync(Order $order): string
    {
        $orderId = (int)$order->getId();
        if ($order->getState() === Order::STATE_PAYMENT_REVIEW) {
            return (string)__('El pago todavía no está confirmado. El pedido se enviará cuando se confirme.');
        }
        if (!$this->records->find($orderId)) {
            $this->records->create([
                'order_id' => $orderId,
                'reference' => $this->mapper->reference($order),
                'session_id' => $this->uuid(),
                'has_fingerprint' => 0,
                'state' => self::QUEUED,
            ]);
        }
        $found = $this->locked($orderId, 5, function (array $record) use ($orderId): void {
            if (in_array($record['state'], [self::SENT, self::DONE], true)) {
                $this->refresh($record);
                return;
            }
            $fields = ['state' => self::QUEUED, 'attempt' => 0, 'next_run' => time() + self::TASK_SECONDS];
            if (!$record['known']) {
                // El comercio pudo corregir el prefijo. Lo que ClearSale ya conoce no cambia de ID.
                $fields['reference'] = $this->mapper->reference($this->load($orderId));
            }
            $this->records->update($orderId, $fields);
            $this->submit($fields + $record);
        });
        if (!$found) {
            return (string)__('El pedido se está procesando. Prueba de nuevo en unos segundos.');
        }
        $record = $this->records->find($orderId);
        if ($record['state'] === self::QUEUED) {
            return (string)__('ClearSale no respondió. El envío se reintentará solo.');
        }
        if ($record['state'] === self::FAILED) {
            return (string)__('El pedido no se pudo analizar. Mira el motivo en los comentarios.');
        }
        if ($record['state'] === self::SKIPPED) {
            return (string)__('No se envió: el pedido está cancelado o cerrado.');
        }
        return 'ClearSale: ' . Status::label((string)$record['code']) . ' (' . $record['code'] . ').';
    }

    /** Decisión recibida por el webhook. Devuelve false si el pedido está en uso o esta tienda no lo envió. */
    public function receive(int $orderId, string $code, string $score): bool
    {
        $isReady = true;
        $found = $this->locked($orderId, 3, function (array $record) use ($code, $score, &$isReady): void {
            // Un aviso solo vale si este pedido lo envió esta tienda: otra puede usar la misma cuenta y los mismos números.
            $isSent = in_array($record['state'], [self::SENT, self::DONE], true)
                || ($record['state'] === self::FAILED && $record['known'] === self::ACCEPTED);
            if (!$isSent) {
                $isReady = false;
                return;
            }
            $this->apply($record, $code, $score);
        });
        return $found && $isReady;
    }

    /** Un solo proceso por pedido. La fila se lee con el bloqueo tomado. */
    private function locked(int $orderId, int $wait, callable $task): bool
    {
        $name = 'csfm_order_' . $orderId;
        if (!$this->locks->lock($name, $wait)) {
            return false;
        }
        $level = $this->level();
        try {
            $record = $this->records->find($orderId);
            if (!$record) {
                return false;
            }
            $task($record);
            return true;
        } catch (\Throwable $e) {
            $this->unwind($level);
            throw $e;
        } finally {
            $this->locks->unlock($name);
        }
    }

    /** Payway no respondió al cobrar: solo se analiza el pedido si después confirma el pago. */
    private function awaitPayment(array $record): void
    {
        $orderId = (int)$record['order_id'];
        if ($this->load($orderId)->getState() !== Order::STATE_PAYMENT_REVIEW) {
            $fields = ['state' => self::QUEUED, 'attempt' => 0];
            $this->records->update($orderId, $fields);
            $this->submit($fields + $record); // Descarta los pedidos cancelados.
            return;
        }
        $attempt = (int)$record['attempt'] + 1;
        if ($attempt > self::MAX_WAITS) {
            $this->fail($record, (string)__('El pago sigue sin confirmarse.'));
            return;
        }
        $this->records->update($orderId, [
            'attempt' => $attempt,
            'next_run' => time() + ($attempt > self::FAST_WAITS ? 600 : 120),
        ]);
    }

    private function submit(array $record): void
    {
        $orderId = (int)$record['order_id'];
        $order = $this->load($orderId);
        $storeId = (int)$order->getStoreId();
        if (in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true)) {
            $this->records->update($orderId, ['state' => self::SKIPPED, 'next_run' => 0, 'card' => null]);
            return;
        }

        $isFirst = !$record['known'];
        $error = null;
        $result = [];
        try {
            if (!$record['managed_status']) {
                $this->hold($order);
            }
            $data = $this->mapper->map($order, $record, $this->card($record));
            $this->client->token($storeId); // Si las credenciales fallan, ClearSale todavía no recibió nada.
            // Se anota antes de enviar: si el proceso se corta, el próximo "ya existe" es de este pedido.
            if ($isFirst) {
                $this->records->update($orderId, ['known' => self::TRIED]);
            }
            $result = $this->client->send($data, $storeId);
        } catch (\Throwable $e) {
            $error = $e;
        }

        if ($isFirst && $error instanceof ApiException && $error->isRefused()) {
            $this->records->update($orderId, ['known' => null]);
        }
        if ($error instanceof ApiException && $error->isDuplicate()) {
            if ($isFirst) {
                $this->fail($record, (string)__(
                    'ClearSale ya tiene un pedido con el ID %1 que esta tienda no envió. Define un "Prefijo del pedido" en los ajustes.',
                    $record['reference']
                ));
                return;
            }
            // Un envío anterior llegó aunque no recibimos la respuesta.
            $result = ['Status' => 'NVO'];
            $error = null;
        }
        if ($error) {
            $attempt = (int)$record['attempt'];
            $isRetryable = $error instanceof ApiException ? $error->isRetryable() : $attempt < self::LOCAL_RETRIES;
            if ($isRetryable && isset(self::RETRY_MINUTES[$attempt])) {
                $this->log->warning($record['reference'], 'envío fallido, se reintenta. ' . $error->getMessage(), $storeId);
                $this->records->update($orderId, [
                    'attempt' => $attempt + 1,
                    'next_run' => time() + self::RETRY_MINUTES[$attempt] * 60,
                ]);
                return;
            }
            $this->fail($record, $error->getMessage());
            return;
        }

        $fields = [
            'state' => self::SENT,
            'known' => self::ACCEPTED,
            'code' => null, // Una respuesta igual a la anterior también es nueva.
            'attempt' => 0,
            'next_run' => time() + self::POLL_MINUTES[0] * 60,
        ];
        if (Status::group((string)$result['Status']) !== Status::ERROR) {
            $fields['card'] = null; // Con un error hay que corregir y enviar otra vez, con los mismos datos.
        }
        $this->records->update($orderId, $fields);
        $this->apply($this->records->find($orderId), (string)$result['Status'], $this->score($result));
    }

    /** Respaldo del webhook. */
    private function poll(array $record): void
    {
        $orderId = (int)$record['order_id'];
        $attempt = (int)$record['attempt'] + 1;
        if ($record['state'] === self::DONE && $attempt <= self::MAX_NOTICES) {
            // La decisión se aplicó, pero el aviso a otros módulos no terminó.
            $this->records->update($orderId, ['attempt' => $attempt]);
            $this->announce($record);
            return;
        }
        if ($record['state'] !== self::SENT) {
            $this->records->update($orderId, ['next_run' => 0]);
            if ($record['state'] === self::DONE) {
                $this->warnUncharged($this->load($orderId));
            }
            return;
        }
        try {
            $this->refresh($record);
        } catch (ApiException $e) {
            if (!$e->isRetryable()) {
                $this->fail($record, $e->getMessage());
                return;
            }
            $this->log->warning($record['reference'], 'consulta fallida. ' . $e->getMessage());
        }
        if ($this->records->find($orderId)['state'] !== self::SENT) {
            return;
        }
        if ($attempt > self::MAX_POLLS) {
            $this->records->update($orderId, ['next_run' => 0]);
            $this->comment($orderId, (string)__('ClearSale: sin decisión después de siete días. Se dejó de consultar.'));
            return;
        }
        $this->records->update($orderId, [
            'attempt' => $attempt,
            'next_run' => time() + (self::POLL_MINUTES[$attempt] ?? 60) * 60,
        ]);
    }

    /** @throws ApiException */
    private function refresh(array $record): void
    {
        $storeId = (int)$this->load((int)$record['order_id'])->getStoreId();
        $result = $this->client->get((string)$record['reference'], $storeId);
        $this->apply($record, (string)$result['Status'], $this->score($result));
    }

    /** Guarda la respuesta y, si el pedido sigue retenido, lo libera o lo rechaza. */
    private function apply(array $record, string $code, string $score): void
    {
        $orderId = (int)$record['order_id'];
        $code = mb_substr($code, 0, 10); // Lo que admite la columna.
        $isFinal = Status::isFinal($code);
        $isError = Status::group($code) === Status::ERROR;
        if ($record['state'] === self::DONE && !$isFinal) {
            return; // Un aviso atrasado no reabre una decisión.
        }

        $order = $this->load($orderId);
        $managed = (string)$record['managed_status'];
        $isPending = $isFinal && $record['state'] === self::DONE && (int)$record['next_run'] > 0;
        // Con un aviso sin terminar, el cobro pudo completar el pedido antes de anotar su estado nuevo.
        $isOurs = $managed !== '' && ($order->getStatus() === $managed
            || ($isPending && Status::group((string)$record['code']) === Status::APPROVED
                && in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)));
        $isWaiting = $isFinal && $isOurs && $managed === self::STATUS_ANALYZING;
        $isNew = $code !== (string)$record['code'];
        $isApplied = false;
        $note = '';

        if ($isNew || $isWaiting || $isError) {
            $note = 'ClearSale: ' . Status::label($code) . " ($code).";
            if ($score !== '') {
                $note .= ' ' . __('Puntaje: %1.', $score);
            }
            if ($isFinal && $managed !== '') {
                if ($isOurs) {
                    $isApplied = true;
                    $managed = $this->decide($order, Status::group($code) === Status::APPROVED);
                } else {
                    $note .= ' ' . __('El estado no se cambió porque alguien lo modificó antes.');
                    if ($order->getPayment()->getAdditionalInformation('state') === 'authorized') {
                        $note .= ' ' . __('El pago está autorizado pero sin cobrar: cobra o anula a mano.');
                    }
                }
            }
        }

        $fields = ['code' => $code, 'managed_status' => $managed !== '' ? $managed : null];
        if ($score !== '') {
            $fields['score'] = $score;
        }
        if ($isFinal) {
            $fields['card'] = null;
        }
        $fields['state'] = $isFinal ? self::DONE : ($isError ? self::FAILED : self::SENT);
        if ($fields['state'] === self::SENT) {
            if ($record['state'] !== self::SENT) {
                // Un error había detenido las consultas.
                $fields['next_run'] = time() + self::POLL_MINUTES[0] * 60;
                $fields['attempt'] = 0;
            }
        } elseif (!$isPending) { // Repetir la decisión no borra el aviso que otro proceso dejó sin terminar.
            $fields['next_run'] = 0;
        }
        if ($isApplied) {
            // Queda una tarea hasta que el aviso termine: si el proceso se corta, el cobro no se pierde.
            $fields['next_run'] = time() + self::TASK_SECONDS;
            $fields['attempt'] = 0;
        }
        $this->saveBoth($order, $note, $fields);
        if ($isApplied || $isPending) {
            $this->announce($fields + $record);
        }
    }

    /** Avisa a otros módulos que se aplicó una decisión. Si no pueden atenderla, se repite más tarde. */
    private function announce(array $record): void
    {
        $orderId = (int)$record['order_id'];
        $order = $this->load($orderId);
        $isApproved = Status::group((string)$record['code']) === Status::APPROVED;
        $fields = ['next_run' => 0];
        // Por estado interno: otro sistema puede usar un estado visible propio.
        $isCurrent = $isApproved
            ? !in_array($order->getState(), [Order::STATE_HOLDED, Order::STATE_CANCELED, Order::STATE_CLOSED], true)
            : $order->getState() === Order::STATE_HOLDED;
        if ($isCurrent) {
            try {
                $this->events->dispatch(self::EVENT_DECISION, ['order' => $order, 'is_approved' => $isApproved]);
            } catch (\Throwable $e) {
                // La decisión ya está guardada: un problema de otro módulo no la deshace.
                $this->log->error((string)$order->getIncrementId(), 'aviso de la decisión. ' . $e->getMessage());
                return;
            }
            if ($isApproved) {
                // Cobrar puede completar el pedido. Con ese estado se reconoce un aviso de fraude posterior.
                $fields['managed_status'] = $this->load($orderId)->getStatus();
            }
        }
        $this->records->update($orderId, $fields);
        if (!$isCurrent) {
            $this->warnUncharged($order);
        }
    }

    /** La decisión no llegó a Payway: alguien tiene que cobrar o anular. */
    private function warnUncharged(Order $order): void
    {
        if ($order->getPayment()->getAdditionalInformation('state') === 'authorized') {
            $this->save($order, 'ClearSale: ' . __('El pago está autorizado pero sin cobrar: cobra o anula a mano.'));
        }
    }

    /** Libera o rechaza. Devuelve el estado en que quedó el pedido. */
    private function decide(Order $order, bool $isApproved): string
    {
        if ($isApproved) {
            if ($order->canUnhold()) {
                $order->unhold();
            }
        } else {
            $this->setHeld($order, self::STATUS_REJECTED);
        }
        return (string)$order->getStatus();
    }

    /** Retiene el pedido mientras no hay decisión. */
    private function hold(Order $order): void
    {
        if ($order->getState() === Order::STATE_HOLDED && $order->getStatus() === self::STATUS_ANALYZING) {
            // Un corte anterior retuvo el pedido sin llegar a anotarlo.
            $this->records->update((int)$order->getId(), ['managed_status' => self::STATUS_ANALYZING]);
            return;
        }
        $canHold = in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PROCESSING, Order::STATE_COMPLETE], true);
        if ($this->config->isPassive((int)$order->getStoreId()) || !$canHold) {
            return;
        }
        $this->setHeld($order, self::STATUS_ANALYZING);
        $this->saveBoth(
            $order,
            (string)__('ClearSale: retenido hasta tener una decisión.'),
            ['managed_status' => self::STATUS_ANALYZING]
        );
    }

    /** Guarda el pedido y su registro juntos: un corte no deja uno sin el otro. */
    private function saveBoth(Order $order, string $note, array $fields): void
    {
        $level = $this->level();
        $this->orderResource->beginTransaction();
        try {
            if ($note !== '') {
                $this->save($order, $note);
            }
            $this->records->update((int)$order->getId(), $fields);
            $this->orderResource->commit();
        } catch (\Throwable $e) {
            $this->unwind($level);
            throw $e;
        }
    }

    private function level(): int
    {
        return (int)$this->orderResource->getConnection()->getTransactionLevel();
    }

    /** Magento no cierra su transacción si otra extensión lanza un Error: quedaría abierta para los demás pedidos. */
    private function unwind(int $level): void
    {
        while ($this->level() > $level) {
            $this->orderResource->rollBack();
        }
    }

    /**
     * Usa la retención de Magento: bloquea envíos y permite liberar con el botón "Unhold".
     *
     * No llama a hold() porque excluye los pedidos completos, como los de productos virtuales.
     */
    private function setHeld(Order $order, string $status): void
    {
        if ($order->getState() !== Order::STATE_HOLDED) {
            $order->setHoldBeforeState($order->getState());
            $order->setHoldBeforeStatus($order->getStatus());
            $order->setState(Order::STATE_HOLDED);
        }
        $order->setStatus($status);
    }

    private function fail(array $record, string $message): void
    {
        $order = $this->load((int)$record['order_id']);
        $message = $this->log->redact($message, (int)$order->getStoreId());
        $this->log->error($record['reference'], $message, (int)$order->getStoreId());
        $this->saveBoth($order, (string)__(
            'ClearSale: el pedido no se pudo analizar. %1 Corrige el problema y usa "Enviar a ClearSale o actualizar".',
            $message
        ), ['state' => self::FAILED, 'next_run' => 0]);
    }

    private function comment(int $orderId, string $note): void
    {
        $this->save($this->load($orderId), $note);
    }

    private function save(Order $order, string $note): void
    {
        $order->addCommentToStatusHistory($note)->setIsCustomerNotified(false);
        $this->orderResource->save($order);
    }

    /** Siempre desde la base: el repositorio de Magento devuelve copias en memoria. */
    private function load(int $orderId): Order
    {
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        if (!$order->getId()) {
            throw new \RuntimeException("No existe el pedido $orderId");
        }
        return $order;
    }

    private function card(array $record): array
    {
        $card = $record['card'] ? json_decode($this->encryptor->decrypt($record['card']), true) : [];
        return is_array($card) ? $card : [];
    }

    private function score(array $result): string
    {
        return is_scalar($result['Score'] ?? null) ? mb_substr((string)$result['Score'], 0, 20) : '';
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
