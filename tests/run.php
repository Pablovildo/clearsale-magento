<?php
/**
 * Pruebas del módulo con el código real de Magento y respuestas simuladas de ClearSale.
 *
 * No necesita una tienda instalada ni toca una base de datos: la tabla y los pedidos viven en memoria.
 *
 * Uso: MAGENTO_PATH=/ruta/a/magento php tests/run.php
 */
declare(strict_types=1);

use Csfm\ClearSale\Controller\Webhook\Status as Webhook;
use Csfm\ClearSale\Cron\Run;
use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\Phone;
use Csfm\ClearSale\Model\Records;
use Csfm\ClearSale\Observer\CaptureCard;
use Csfm\ClearSale\Observer\StartAnalysis;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;

if (is_dir((getenv('MAGENTO_PATH') ?: '.') . '/generated/metadata')) {
    exit("Magento está compilado y no acepta las piezas simuladas. Usa una copia sin compilar.\n");
}
require (getenv('MAGENTO_PATH') ?: '.') . '/app/bootstrap.php';
error_reporting(E_ALL);

/** Estado compartido por las piezas simuladas. */
final class World
{
    public static array $records = [];
    public static array $orders = [];
    public static array $config = [];
    public static array $responses = [];
    public static array $requests = [];
    public static array $locks = [];
    public static array $cookies = [];
    public static array $logs = [];
    public static array $decisions = [];
    public static bool $breakSave = false;
    public static bool $dieAfterSave = false;
    public static ?\Closure $listener = null;
    public static ?\Closure $during = null;
}

class MemoryRecords extends Records
{
    public function __construct() {}
    public function find(int $orderId): ?array { return World::$records[$orderId] ?? null; }
    public function findByReference(string $reference): ?array
    {
        foreach (array_reverse(World::$records) as $record) {
            if (strcasecmp((string)$record['reference'], $reference) === 0) {
                return $record;
            }
        }
        return null;
    }
    public function create(array $record): void
    {
        World::$records[$record['order_id']] = $record + [
            'reference' => null, 'has_fingerprint' => 1, 'known' => null, 'code' => null, 'score' => null,
            'managed_status' => null, 'attempt' => 0, 'next_run' => 0, 'card' => null,
        ];
    }
    public function update(int $orderId, array $fields): void
    {
        World::$records[$orderId] = $fields + World::$records[$orderId];
    }
    public function due(int $limit): array
    {
        return array_keys(array_filter(World::$records, static fn($r) => $r['next_run'] > 0 && $r['next_run'] <= time()));
    }
}

class MemoryOrders extends \Magento\Sales\Model\ResourceModel\Order
{
    public static array $snapshots = [];
    public function beginTransaction() { self::$snapshots[] = [World::$records, World::$orders]; return $this; }
    public function commit() { array_pop(self::$snapshots); return $this; }
    public function rollBack() { [World::$records, World::$orders] = array_pop(self::$snapshots); return $this; }
    public function __construct() {}
    public function getConnection() { return new class { public function getTransactionLevel() { return count(MemoryOrders::$snapshots); } }; }
    public function getIdFieldName() { return 'entity_id'; }
    public function save(\Magento\Framework\Model\AbstractModel $order)
    {
        if (World::$breakSave) {
            throw new \RuntimeException('base de datos caída');
        }
        World::$orders[$order->getId()] = $order;
        if (World::$dieAfterSave) {
            World::$dieAfterSave = false;
            throw new \RuntimeException('proceso cortado');
        }
        return $this;
    }
    public function load(\Magento\Framework\Model\AbstractModel $order, $value, $field = null)
    {
        if (isset(World::$orders[$value])) {
            $order->setData(World::$orders[$value]->getData());
            $order->setPayment(World::$orders[$value]->getPayment());
        }
        return $this;
    }
}

class FakeCurl extends Curl
{
    private array $answer = [];
    public function __construct() {}
    public function setTimeout($value) {}
    public function setHeaders($headers) {}
    public function setOption($name, $value) {}
    public function post($uri, $params)
    {
        $path = substr($uri, strpos($uri, '/api/') + 5);
        World::$requests[] = [$path, json_decode($params, true)];
        if ($path !== 'auth/login' && World::$during) {
            (World::$during)();
        }
        $this->answer = array_shift(World::$responses[$path]) ?? [500, ['Message' => 'sin respuesta preparada']];
        if ($this->answer[0] === 0) {
            throw new \Exception('Operation timed out');
        }
    }
    public function getStatus() { return $this->answer[0]; }
    public function getBody() { return json_encode($this->answer[1]); }
}
class FakeCurlFactory extends CurlFactory
{
    public function __construct() {}
    public function create(array $data = []) { return new FakeCurl(); }
}

class MemoryLocks implements LockManagerInterface
{
    public function lock(string $name, int $timeout = -1): bool
    {
        return isset(World::$locks[$name]) ? false : World::$locks[$name] = true;
    }
    public function unlock(string $name): bool { unset(World::$locks[$name]); return true; }
    public function isLocked(string $name): bool { return isset(World::$locks[$name]); }
}

class MemoryConfig implements ScopeConfigInterface
{
    public function getValue($path, $scopeType = 'default', $scopeCode = null)
    {
        $field = str_replace('csfm_clearsale/general/', '', $path, $count);
        return $count ? (World::$config[$field] ?? null) : null;
    }
    public function isSetFlag($path, $scopeType = 'default', $scopeCode = null) { return (bool)$this->getValue($path); }
}

class MemoryCookies implements \Magento\Framework\Stdlib\CookieManagerInterface
{
    public function setSensitiveCookie($name, $value, $metadata = null) {}
    public function setPublicCookie($name, $value, $metadata = null) {}
    public function getCookie($name, $default = null) { return World::$cookies[$name] ?? $default; }
    public function deleteCookie($name, $metadata = null) { unset(World::$cookies[$name]); }
}

class MemoryCache implements \Magento\Framework\App\CacheInterface
{
    private array $data = [];
    public function getFrontend() { return null; }
    public function load($id) { return $this->data[$id] ?? false; }
    public function save($data, $id, $tags = [], $lifeTime = null) { $this->data[$id] = $data; return true; }
    public function remove($id) { unset($this->data[$id]); return true; }
    public function clean($tags = []) { $this->data = []; return true; }
}

class PlainEncryptor implements \Magento\Framework\Encryption\EncryptorInterface
{
    public function getHash($password, $salt = false) { return ''; }
    public function hash($data) { return ''; }
    public function validateHash($password, $hash) { return true; }
    public function isValidHash($password, $hash) { return true; }
    public function validateHashVersion($hash, $validateCount = false) { return true; }
    public function encrypt($data) { return '0:3:' . strrev(base64_encode($data)); }
    public function decrypt($data) { return base64_decode(strrev(substr($data, 4))); }
    public function validateKey($key) { return true; }
}

/** Anota las decisiones que se avisan a otros módulos. */
class RecordedEvents implements \Magento\Framework\Event\ManagerInterface
{
    public function dispatch($eventName, array $data = [])
    {
        if ($eventName === Analysis::EVENT_DECISION) {
            if (World::$listener) {
                (World::$listener)();
            }
            World::$decisions[] = [(int)$data['order']->getId(), $data['is_approved'], record((int)$data['order']->getId())['state']];
        }
    }
}

class MemoryLogger extends \Psr\Log\AbstractLogger
{
    public function log($level, $message, array $context = []): void { World::$logs[] = "$level $message"; }
}

class TestStore extends DataObject
{
    public function isActive() { return true; }
    public function getConfig($path) { return null; }
}

class OneStore implements \Magento\Store\Model\StoreManagerInterface
{
    public function setIsSingleStoreModeAllowed($value) {}
    public function hasSingleStore() { return true; }
    public function isSingleStoreMode() { return true; }
    public function getStore($storeId = null) { return new TestStore(['id' => 1, 'store_id' => 1]); }
    public function getStores($withDefault = false, $codeKey = false) { return [$this->getStore()]; }
    public function getWebsite($websiteId = null) { return new DataObject(['id' => 1]); }
    public function getWebsites($withDefault = false, $codeKey = false) { return []; }
    public function reinitStores() {}
    public function getDefaultStoreView() { return $this->getStore(); }
    public function getGroup($groupId = null) { return null; }
    public function getGroups($withDefault = false) { return []; }
    public function setCurrentStore($store) {}
}

class TestQuote extends \Magento\Quote\Model\Quote
{
    private int $testId;
    public function __construct(int $id) { $this->testId = $id; }
    public function getId() { return $this->testId; }
}
class TestQuotePayment extends \Magento\Quote\Model\Quote\Payment
{
    private TestQuote $testQuote;
    public function __construct(TestQuote $quote) { $this->testQuote = $quote; }
    public function getQuote() { return $this->testQuote; }
}

/** Conexión vacía: algunas clases de Magento la piden al construirse. */
class NoConnection extends \Magento\Framework\DB\Adapter\Pdo\Mysql
{
    public function __construct() {}
    public function __destruct() {}
    public function select()
    {
        return new class extends \Magento\Framework\DB\Select {
            public function __construct() {}
            public function getConnection() { return new NoConnection(); }
            public function __call($name, array $args) { return $this; }
            public function from($name, $cols = '*', $schema = null) { return $this; }
            public function where($cond, $value = null, $type = null) { return $this; }
            public function join($name, $cond, $cols = '*', $schema = null) { return $this; }
        };
    }
    public function fetchAll($sql, $bind = [], $fetchMode = null) { return []; }
    public function fetchRow($sql, $bind = [], $fetchMode = null) { return []; }
    public function fetchPairs($sql, $bind = []) { return []; }
    public function fetchCol($sql, $bind = []) { return []; }
    public function fetchOne($sql, $bind = []) { return false; }
    public function describeTable($tableName, $schemaName = null) { return []; }
    public function quoteInto($text, $value, $type = null, $count = null) { return $text; }
}
class NoDatabase extends \Magento\Framework\App\ResourceConnection
{
    public function __construct() {}
    public function getConnection($resourceName = self::DEFAULT_CONNECTION) { return new NoConnection(); }
    public function getConnectionByName($connectionName) { return new NoConnection(); }
    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION) { return (string)(is_array($modelEntity) ? $modelEntity[0] : $modelEntity); }
}

/** Guarda el código de respuesta sin dibujar la página. */
class FakeJson extends \Magento\Framework\Controller\Result\Json
{
    public int $code = 200;
    public function __construct() {}
    public function setHttpResponseCode($httpCode) { $this->code = $httpCode; return $this; }
    public function setData($data, $cycleCheck = false, $options = []) { return $this; }
}
class FakeJsonFactory extends \Magento\Framework\Controller\Result\JsonFactory
{
    public function __construct() {}
    public function create(array $data = []) { return new FakeJson(); }
}

class NoCategories extends \Magento\Catalog\Model\ResourceModel\Category\CollectionFactory
{
    public function __construct() {}
}

class TestAddress extends Order\Address
{
    public function getRegionCode() { return $this->getData('region_code'); }
}

class TestItem extends Order\Item
{
    public function getProduct() { return null; }
}

class TestOrder extends Order
{
    public function getAllVisibleItems() { return $this->getData('test_items'); }
    public function getBillingAddress() { return $this->getData('test_billing'); }
    public function getShippingAddress() { return $this->getData('test_shipping'); }
}
class TestOrderFactory extends OrderFactory
{
    public function __construct() {}
    public function create(array $data = []) { return $GLOBALS['om']->create(TestOrder::class); }
}

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->configure(['preferences' => [
    ScopeConfigInterface::class => MemoryConfig::class,
    \Magento\Framework\App\ResourceConnection::class => NoDatabase::class,
    Records::class => MemoryRecords::class,
    \Magento\Sales\Model\ResourceModel\Order::class => MemoryOrders::class,
    OrderFactory::class => TestOrderFactory::class,
    CurlFactory::class => FakeCurlFactory::class,
    LockManagerInterface::class => MemoryLocks::class,
    \Magento\Framework\Event\ManagerInterface::class => RecordedEvents::class,
    \Magento\Framework\Stdlib\CookieManagerInterface::class => MemoryCookies::class,
    \Magento\Framework\App\CacheInterface::class => MemoryCache::class,
    \Magento\Framework\Encryption\EncryptorInterface::class => PlainEncryptor::class,
    \Magento\Store\Model\StoreManagerInterface::class => OneStore::class,
    \Magento\Catalog\Model\ResourceModel\Category\CollectionFactory::class => NoCategories::class,
], \Csfm\ClearSale\Model\Log::class => ['arguments' => ['logger' => ['instance' => MemoryLogger::class]]]]);
$om->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');

$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    $failures += $ok ? 0 : 1;
    echo $ok ? '  ok    ' : '  FALLA ', $name, "\n";
    if (!$ok) {
        echo '        obtenido: ', json_encode($actual, JSON_UNESCAPED_UNICODE), "\n        esperado: ", json_encode($expected, JSON_UNESCAPED_UNICODE), "\n";
    }
}

/** Arma un pedido como lo deja el módulo de Payway. */
function order(array $data = [], array $info = [], array $response = []): Order
{
    global $om;
    static $id = 100;
    $id++;
    $address = [
        'firstname' => 'Ana', 'lastname' => 'Pérez', 'street' => "Av. Corrientes 1234\nPiso 5", 'city' => 'CABA',
        'region_code' => 'AR-C', 'region' => 'Ciudad Autónoma de Buenos Aires', 'postcode' => 'C1043AAZ',
        'country_id' => 'AR', 'telephone' => '+54 9 11 5555-4444',
    ];
    $order = $om->create(TestOrder::class);
    $payment = $om->create(Order\Payment::class);
    $payment->setData([
        'method' => 'decidir', 'last_trans_id' => '987654', 'base_amount_ordered' => 12100.0, 'cc_last4' => '4905',
        'additional_information' => $info + [
            'token' => 't', 'bin' => '450799', 'cc_type' => '1', 'cc_exp_month' => '08', 'cc_exp_year' => '30',
            'last_four_digits' => '4905', 'installments' => 6, 'ticket' => '7297', 'card_authorization_code' => '163524',
        ],
        'cc_debug_response_body' => json_encode($response + ['id' => 987654, 'payment_method_id' => 1, 'bin' => '450799', 'status_details' => ['ticket' => '7297']]),
    ]);
    $item = $om->create(TestItem::class);
    $item->setData([
        'sku' => 'REMERA-M', 'name' => 'Remera', 'qty_ordered' => 2, 'base_row_total' => 10000.0, 'base_tax_amount' => 2100.0,
        'base_discount_amount' => 1000.0, 'base_discount_tax_compensation_amount' => 0.0,
    ]);
    $order->setData($data + [
        'entity_id' => $id, 'increment_id' => '000000' . $id, 'store_id' => 1, 'state' => 'processing', 'status' => 'processing',
        'created_at' => '2026-12-30 18:00:00', 'customer_email' => 'ana@example.com', 'customer_id' => 7,
        'base_grand_total' => 12100.0, 'base_shipping_incl_tax' => 1000.0, 'base_currency_code' => 'ARS', 'remote_ip' => '181.30.1.2',
        'status_histories' => [], 'test_items' => [$item],
        'test_billing' => $om->create(TestAddress::class)->setData(($data['billing'] ?? []) + $address),
        'test_shipping' => $om->create(TestAddress::class)->setData(($data['shipping'] ?? []) + $address),
    ]);
    $order->setPayment($payment);
    return World::$orders[$id] = $order;
}

const SESSION = '0b0e1c5a-1111-4222-8333-444455556666';
const CARD = ['card_holder_name' => 'ANA PEREZ', 'card_holder_doc_number' => '30.123.456', 'cc_number' => '4507990000004905', 'cc_cid' => '123'];

/** Simula la compra: captura en el formulario y pedido creado. */
function buy(Order $order, array $card = CARD): int
{
    global $om;
    $quote = new TestQuote(5000 + (int)$order->getId());
    $payment = new TestQuotePayment($quote);
    $om->get(CaptureCard::class)->execute(new Observer(['payment_model' => $payment, 'data' => new DataObject(['additional_data' => $card])]));
    $om->get(StartAnalysis::class)->execute(new Observer(['order' => $order, 'quote' => $quote]));
    return (int)$order->getId();
}
function record(int $id): ?array { return World::$records[$id] ?? null; }
function status(int $id): string { return World::$orders[$id]->getState() . '/' . World::$orders[$id]->getStatus(); }
function notes(int $id): string
{
    return implode(' # ', array_map(static fn($h) => $h->getComment(), World::$orders[$id]->getStatusHistories()));
}
/** El mismo pedido por los tres eventos de una compra. */
function dispatch(string $event, Order $order, ?TestQuote $quote = null): void
{
    global $om;
    $om->get(StartAnalysis::class)->execute(new Observer(
        ['event' => new \Magento\Framework\Event(['name' => $event]), 'order' => $order, 'quote' => $quote]
    ));
}
/** Prepara respuestas y corre la tarea programada, como si ya fuera la hora. */
function run(string $path, array ...$responses): void
{
    global $om;
    World::$responses[$path] = $responses;
    World::$requests = [];
    foreach (World::$records as &$record) {
        $record['next_run'] = $record['next_run'] ? 1 : 0;
    }
    unset($record);
    $om->get(Run::class)->execute();
}
function decision(string $code, $score = 12.5): array { return [200, ['Orders' => [['ID' => 'X', 'Status' => $code, 'Score' => $score]]]]; }
function webhook(array $body, string $key = 'clave-api'): int
{
    global $om;
    $request = $om->create(\Magento\Framework\App\Request\Http::class);
    $request->getHeaders()->addHeaderLine('clearsale-apikey', $key);
    $request->setContent(json_encode($body));
    return (new Webhook(
        $request,
        new FakeJsonFactory(),
        $om->get(\Csfm\ClearSale\Model\Config::class),
        $om->get(Records::class),
        $om->get(Analysis::class),
        $om->get(OrderFactory::class),
        $om->get(\Magento\Sales\Model\ResourceModel\Order::class)
    ))->execute()->code;
}
function reset_world(array $config = []): void
{
    World::$records = World::$orders = World::$logs = World::$locks = World::$decisions = [];
    World::$breakSave = World::$dieAfterSave = false;
    World::$listener = null;
    World::$during = null;
    World::$cookies = ['csfm_sid' => SESSION];
    World::$config = $config + [
        'enabled' => '1', 'environment' => 'sandbox', 'api_key' => '0:3:' . strrev(base64_encode('clave-api')), 'client_id' => 'cliente-1234567',
        'client_secret' => 'secreto', 'location' => 'USA', 'passive' => '0', 'reference_prefix' => 'AR-',
    ];
    World::$responses = ['auth/login' => array_fill(0, 9, [200, ['Token' => ['Value' => 'tok', 'ExpirationDate' => gmdate('c', time() + 7200)]]])];
}

echo "Datos enviados\n";
reset_world();
$id = buy(order());
check('retenido al pagar', status($id), 'holded/csfm_analyzing');
check('la cookie se renueva', World::$cookies, []);
check('no guarda número ni código', (bool)preg_match('/4507990000004905|\b123\b/', json_encode(World::$records) . base64_decode(strrev(substr((string)record($id)['card'], 4)))), false);
run('order/send', decision('NVO'));
$sent = end(World::$requests)[1]['Orders'][0];
check('credenciales y región', array_intersect_key(end(World::$requests)[1], ['ApiKey' => 1, 'LoginToken' => 1, 'AnalysisLocation' => 1]), ['ApiKey' => 'clave-api', 'LoginToken' => 'tok', 'AnalysisLocation' => 'USA']);
check('pago', $sent['Payments'], [[
    'Date' => '2026-12-30T18:00:00+00:00', 'Amount' => 12100.0, 'Type' => 1, 'QtyInstallments' => 6, 'CardBin' => '450799', 'CardEndNumber' => '4905',
    'CardType' => 3, 'CardExpirationDate' => '08/2030', 'CardHolderName' => 'ANA PEREZ', 'Nsu' => '7297',
]]);
check('comprador', $sent['BillingData'], [
    'ID' => '7', 'Type' => 1, 'Name' => 'Ana Pérez', 'Email' => 'ana@example.com', 'LegalDocument' => '30123456',
    'Address' => ['AddressLine1' => 'Av. Corrientes 1234', 'AddressLine2' => 'Piso 5', 'City' => 'CABA', 'State' => 'C', 'ZipCode' => 'C1043AAZ', 'Country' => 'AR'],
    'Phones' => [['Type' => 0, 'AreaCode' => '11', 'Number' => '55554444', 'CountryCode' => '54']],
]);
check('totales', [$sent['TotalItems'], $sent['TotalShipping'], $sent['TotalOrder'], $sent['Currency']], [11100.0, 1000.0, 12100.0, 'ARS']);
check('producto', $sent['Items'], [['ProductId' => 'REMERA-M', 'ProductTitle' => 'Remera', 'Price' => 5550.0, 'Quantity' => 2]]);
check('ID, sesión, IP y primer análisis', [$sent['ID'], $sent['SessionID'], $sent['IP'], $sent['Reanalysis']], ["AR-000000$id", SESSION, '181.30.1.2', false]);
check('campos propios', array_column($sent['CustomFields'], 'Value', 'Name'), ['GATEWAY' => 'decidir', 'TRANSACTION_ID' => '987654']);
check('titular y DNI borrados tras el envío', record($id)['card'], null);
check('sigue retenido sin decisión', status($id), 'holded/csfm_analyzing');

echo "Variantes de los datos\n";
reset_world(['document_source' => 'customer_taxvat']);
$id = buy(order([
    'customer_taxvat' => '27-30123456-4', 'remote_ip' => '10.0.0.4', 'x_forwarded_for' => '190.2.3.4, 10.0.0.9', 'customer_id' => null,
    'shipping' => ['firstname' => 'Juan', 'region_code' => 'Córdoba', 'region' => 'Córdoba', 'postcode' => ''],
], ['installments' => 13, 'rule_detail' => '{"fee_period":"3","fee_to_send":"13"}'], ['payment_method_id' => 24]));
run('order/send', decision('NVO'));
$sent = end(World::$requests)[1]['Orders'][0];
check('cuotas reales de la promoción', $sent['Payments'][0]['QtyInstallments'], 3);
check('marca local', $sent['Payments'][0]['CardType'], 4);
check('documento elegido en los ajustes', $sent['BillingData']['LegalDocument'], '27301234564');
check('el documento no va a otra persona', isset($sent['ShippingData']['LegalDocument']), false);
check('provincia escrita como texto y sin código postal', [$sent['ShippingData']['Address']['State'], $sent['ShippingData']['Address']['ZipCode']], ['X', '00000000']);
check('IP real detrás de un proxy', $sent['IP'], '190.2.3.4');
check('IP: la escrita por el comprador no vale', \Csfm\ClearSale\Model\BuyerIp::find('127.0.0.1', '200.45.10.20, 181.30.1.2'), '181.30.1.2');
check('IP: conexión directa', \Csfm\ClearSale\Model\BuyerIp::find('181.30.1.2', '200.45.10.20'), '181.30.1.2');
check('IP: detrás de Cloudflare', \Csfm\ClearSale\Model\BuyerIp::find('172.70.1.1', '200.45.10.20, 181.30.1.2'), '181.30.1.2');
check('IP: detrás de Cloudflare, con IPv6', \Csfm\ClearSale\Model\BuyerIp::find('10.0.0.4', '2800:810:1::5, 2606:4700:10::1'), '2800:810:1::5');
check('invitado', strpos($sent['BillingData']['ID'], 'guest-'), 0);
check('tarjeta escrita como nombre: se descarta', (function () {
    reset_world();
    $id = buy(order(), ['card_holder_name' => '4507990000004905', 'card_holder_doc_number' => '30123456'] + CARD);
    run('order/send', decision('NVO'));
    return isset(end(World::$requests)[1]['Orders'][0]['Payments'][0]['CardHolderName']);
})(), false);
foreach (['011 15 5555-4444' => ['11', '55554444'], '0351 155 123456' => ['351', '5123456'], '2966 42-1234' => ['', '2966421234']] as $phone => $expected) {
    $parsed = Phone::parse((string)$phone, 'AR')[0];
    check("teléfono $phone", [$parsed['AreaCode'], $parsed['Number']], $expected);
}

echo "Decisiones\n";
reset_world();
$id = buy(order());
run('order/send', decision('NVO'));
check('webhook: aprobado', [webhook(['ID' => "ar-000000$id", 'Status' => 'APA', 'Score' => '3.1']), status($id), record($id)['state'], record($id)['next_run']], [200, 'processing/processing', 'done', 0]);
check('webhook: aviso atrasado se ignora', [webhook(['ID' => "AR-000000$id", 'Status' => 'NVO']), record($id)['code']], [200, 'APA']);
$before = substr_count(notes($id), 'APA');
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
check('webhook repetido no repite la nota', substr_count(notes($id), 'APA'), $before);
webhook(['ID' => "AR-000000$id", 'Status' => 'FRD']);
check('fraude confirmado después: vuelve a retener', status($id), 'holded/csfm_rejected');
webhook(['ID' => "AR-000000$id", 'Status' => 'APM']);
check('un analista lo aprueba', status($id), 'processing/processing');

$id = buy(order());
run('order/send', decision('RPA', 99));
check('rechazado en la respuesta', [status($id), record($id)['state'], record($id)['score']], ['holded/csfm_rejected', 'done', '99']);
World::$orders[$id]->unhold();
check('el comercio puede liberarlo', status($id), 'processing/processing');

$id = buy(order(['state' => 'complete', 'status' => 'complete']));
check('producto virtual: también se retiene', status($id), 'holded/csfm_analyzing');
run('order/send', decision('APA'));
check('producto virtual: vuelve a completo', status($id), 'complete/complete');

$id = buy(order());
run('order/send', decision('NVO'));
World::$orders[$id]->unhold();
webhook(['ID' => "AR-000000$id", 'Status' => 'RPA']);
check('liberado a mano: no se toca', [status($id), strpos(notes($id), 'alguien lo modificó') !== false], ['processing/processing', true]);

$id = buy(order());
run('order/send', decision('NVO'));
run('order/get', decision('AMA'));
check('consulta: en análisis manual', [record($id)['code'], record($id)['attempt'], record($id)['next_run'] > time() + 500], ['AMA', 1, true]);
run('order/get', [0, []]);
check('consulta fallida: se repite', [record($id)['state'], record($id)['attempt']], ['sent', 2]);
World::$breakSave = true;
run('order/get', decision('APA'));
World::$breakSave = false;
check('si no se pudo guardar el pedido, la decisión no se pierde', record($id)['state'], 'sent');
run('order/get', decision('APA'));
check('consulta: aprobado', [status($id), record($id)['state']], ['processing/processing', 'done']);

echo "Procesos cortados\n";
reset_world();
$order = order(['quote_id' => 7001]);
$id = (int)$order->getId();
dispatch('sales_order_save_after', $order);
check('guardar un pedido que no viene de una compra no lo anota', record($id), null);
$quote = new TestQuote(7001);
$om->get(CaptureCard::class)->execute(new Observer(['payment_model' => new TestQuotePayment($quote), 'data' => new DataObject(['additional_data' => CARD])]));
dispatch('sales_model_service_quote_submit_before', $order, $quote);
dispatch('sales_order_save_after', $order);
check('queda en la cola con el mismo guardado del pedido', [record($id)['state'], record($id)['session_id'], record($id)['next_run'] > time() + 200, status($id)], ['queued', SESSION, true, 'processing/processing']);
run('order/send', decision('NVO'));
check('la compra se cortó: el cron lo retiene y lo envía con sus datos', [status($id), record($id)['state'], end(World::$requests)[1]['Orders'][0]['BillingData']['LegalDocument']], ['holded/csfm_analyzing', 'sent', '30123456']);
$order = order(['quote_id' => 7002]);
$id = (int)$order->getId();
dispatch('sales_model_service_quote_submit_before', $order, new TestQuote(7002));
dispatch('sales_order_save_after', $order);
dispatch('sales_model_service_quote_submit_success', $order, new TestQuote(7002));
check('la compra termina: se retiene en el momento', [status($id), record($id)['session_id'], record($id)['next_run'] <= time(), World::$cookies], ['holded/csfm_analyzing', SESSION, true, []]);

World::$records = [$id => record($id)];
run('order/send', decision('NVO'));
World::$dieAfterSave = true;
run('order/get', decision('APA'));
check('se corta al guardar la decisión: no queda a medias', record($id)['state'], 'sent');
World::$orders[$id]->setState('holded')->setStatus('csfm_analyzing')->setHoldBeforeState('processing')->setHoldBeforeStatus('processing');
World::$decisions = [];
World::$listener = static function () { throw new \RuntimeException('Payway: el pedido está en uso.'); };
run('order/get', decision('APA'));
check('el cobro no se pudo hacer: queda una tarea', [status($id), record($id)['state'], record($id)['next_run'] > time(), World::$decisions], ['processing/processing', 'done', true, []]);
World::$listener = null;
run('order/get');
check('la tarea repite el aviso una sola vez', [World::$decisions, record($id)['next_run'], World::$requests], [[[$id, true, 'done']], 0, []]);
World::$decisions = World::$records = [];
$id = buy(order());
run('order/send', decision('NVO'));
World::$listener = static function (): void { throw new \RuntimeException('proceso cortado'); };
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
World::$listener = null;
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
check('si ClearSale repite la decisión, el aviso pendiente se completa', [World::$decisions, record($id)['next_run']], [[[$id, true, 'done']], 0]);
foreach (['APA' => 'csfm_rejected', 'RPA' => 'complete'] as $first => $expected) {
    World::$decisions = World::$records = [];
    $id = buy(order());
    run('order/send', decision('NVO'));
    World::$listener = static function (): void { throw new \RuntimeException('proceso cortado'); };
    webhook(['ID' => "AR-000000$id", 'Status' => $first]);
    World::$listener = null;
    World::$orders[$id]->setState('complete')->setStatus('complete');
    webhook(['ID' => "AR-000000$id", 'Status' => 'FRD']);
    check("$first sin terminar, pedido completo y después un fraude", World::$orders[$id]->getStatus(), $expected);
}
World::$decisions = World::$records = [];
$id = buy(order());
run('order/send', decision('NVO'));
World::$listener = static function () { throw new \RuntimeException('en uso'); };
run('order/get', decision('APA'));
World::$listener = null;
World::$orders[$id]->setState('canceled')->setStatus('canceled');
run('order/get');
check('si el pedido cambió, no se repite', [World::$decisions, record($id)['next_run']], [[], 0]);

World::$decisions = World::$records = [];
$id = buy(order());
run('order/send', decision('NVO'));
World::$orders[$id]->getPayment()->setAdditionalInformation('state', 'authorized');
World::$listener = static function () { throw new \RuntimeException('en uso'); };
run('order/get', decision('APA'));
World::$orders[$id]->setStatus('picking');
World::$listener = null;
run('order/get');
check('otro sistema cambió el estado visible: igual se avisa', [World::$decisions, record($id)['next_run']], [[[$id, true, 'done']], 0]);
World::$decisions = World::$records = [];
$id = buy(order());
run('order/send', decision('NVO'));
World::$orders[$id]->getPayment()->setAdditionalInformation('state', 'authorized');
World::$listener = static function () { throw new \RuntimeException('en uso'); };
run('order/get', decision('APA'));
for ($i = 0; $i < 14; $i++) {
    run('order/get');
}
World::$listener = null;
check('si nunca se pudo cobrar, un comentario lo pide', [record($id)['next_run'], substr_count(notes($id), 'cobra o anula a mano')], [0, 1]);
World::$records = [];
$id = buy(order());
World::$records[$id]['managed_status'] = null;
World::$orders[$id]->setState('processing')->setStatus('processing');
World::$breakSave = true;
run('order/send', decision('NVO'));
World::$breakSave = false;
check('la base falla al retener: se reintenta', [record($id)['state'], record($id)['next_run'] > time()], ['queued', true]);
run('order/send', decision('NVO'));
check('y después se retiene y se envía', [record($id)['state'], status($id)], ['sent', 'holded/csfm_analyzing']);

echo "Webhook: seguridad\n";
reset_world();
$id = buy(order());
check('clave incorrecta', webhook(['ID' => "AR-000000$id", 'Status' => 'APA'], 'otra'), 401);
check('sin clave', webhook(['ID' => "AR-000000$id", 'Status' => 'APA'], ''), 401);
check('estado desconocido', webhook(['ID' => "AR-000000$id", 'Status' => 'XXX']), 400);
check('pedido desconocido', webhook(['ID' => 'AR-1', 'Status' => 'APA']), 404);
check('todavía en cola', [webhook(['ID' => "AR-000000$id", 'Status' => 'APA']), status($id)], [409, 'holded/csfm_analyzing']);
$code = 0;
World::$during = static function () use ($id, &$code) {
    $code = webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
};
run('order/send', decision('NVO'));
World::$during = null;
check('llega durante el envío', [$code, record($id)['state']], [409, 'sent']);

echo "Errores y reintentos\n";
reset_world();
$id = buy(order());
run('order/send', [0, []]);
check('sin respuesta: se reintenta y sigue retenido', [record($id)['state'], record($id)['attempt'], status($id), record($id)['card'] !== null], ['queued', 1, 'holded/csfm_analyzing', true]);
run('order/send', [400, ['Message' => 'Order already exists']]);
check('el envío perdido había llegado', [record($id)['state'], record($id)['known']], ['sent', 'accepted']);

$id = buy(order());
run('order/send', [400, ['Message' => 'Order already exists']]);
check('duplicado de otra tienda: no toma su decisión', [record($id)['state'], strpos(notes($id), 'Prefijo') !== false], ['failed', true]);
check('aviso sobre un pedido de otra tienda', [webhook(['ID' => "AR-000000$id", 'Status' => 'APA']), status($id)], [409, 'holded/csfm_analyzing']);
World::$config['reference_prefix'] = 'AR2-';
World::$responses['order/send'] = [decision('NVO')];
$om->get(Analysis::class)->sync(World::$orders[$id]);
check('corregir el prefijo y reenviar', [record($id)['state'], record($id)['reference']], ['sent', "AR2-000000$id"]);

$id = buy(order());
World::$config['client_id'] = 'cuenta-sin-token';
$logins = World::$responses['auth/login'];
World::$responses['auth/login'] = [[500, []]];
run('order/send');
World::$responses['auth/login'] = $logins;
check('sin login no hubo envío', [record($id)['state'], record($id)['known']], ['queued', null]);
run('order/send', [429, []]);
check('envío no aceptado', [record($id)['state'], record($id)['known']], ['queued', null]);
run('order/send', [400, ['Message' => 'Order already exists']]);
check('por eso un duplicado es de otra tienda', record($id)['state'], 'failed');

$id = buy(order());
run('order/send', decision('ERR'));
check('con un error conserva los datos de la tarjeta para el reenvío', (bool)record($id)['card'], true);
check('tras un error de ClearSale, su aviso sí vale', [webhook(['ID' => "AR2-000000$id", 'Status' => 'APA']), status($id)], [200, 'processing/processing']);
check('con la decisión se borran', record($id)['card'], null);
$id = buy(order());
run('order/send', decision('ERR'));
webhook(['ID' => "AR2-000000$id", 'Status' => 'AMA']);
check('si vuelve a análisis después de un error, se sigue consultando', [record($id)['state'], record($id)['next_run'] > time()], ['sent', true]);
$id = buy(order());
run('order/send', decision('ESTADO-DESCONOCIDO'));
check('estado desconocido y largo: entra en la columna', [record($id)['state'], record($id)['code']], ['sent', 'ESTADO-DES']);

$id = buy(order());
run('order/send', [400, ['ModelState' => ['Email' => ['ana@example.com no es válido']]]]);
check('dato inválido: error visible y sin correo', [record($id)['state'], strpos(notes($id), '*** no es válido') !== false, status($id)], ['failed', true, 'holded/csfm_analyzing']);

$id = buy(order());
run('order/send', [401, []], decision('NVO'));
check('token vencido: se renueva', record($id)['state'], 'sent');

$id = buy(order());
for ($i = 0; $i < 8; $i++) {
    run('order/send', [503, []]);
}
check('agota los reintentos', [record($id)['state'], record($id)['next_run']], ['failed', 0]);
World::$responses['order/send'] = [decision('APA')];
$om->get(Analysis::class)->sync(World::$orders[$id]);
check('reenvío manual', [record($id)['state'], status($id)], ['done', 'processing/processing']);

$id = buy(order());
World::$orders[$id]->setState('canceled')->setStatus('canceled');
run('order/send');
check('cancelado antes del envío: no se manda', [record($id)['state'], record($id)['card'], in_array('order/send', array_column(World::$requests, 0), true)], ['skipped', null, false]);
check('sin secretos en el registro', (bool)preg_match('/clave-api|secreto|@example/', implode("\n", World::$logs)), false);

echo "Qué pedidos se analizan\n";
reset_world(['passive' => '1']);
$id = buy(order());
run('order/send', decision('RPA'));
check('modo pasivo: solo informa', [status($id), record($id)['code'], strpos(notes($id), 'RPA') !== false], ['processing/processing', 'RPA', true]);
$other = order();
$other->getPayment()->setMethod('checkmo');
check('otro medio de pago', record(buy($other)), null);
check('pedido sin pagar', record(buy(order(['state' => 'new', 'status' => 'pending']))), null);
World::$config['enabled'] = '0';
check('módulo apagado', record(buy(order())), null);
reset_world();
World::$cookies = ['csfm_sid' => 'x"; DROP'];
$id = buy(order());
check('cookie manipulada: sesión propia', [record($id)['has_fingerprint'], (bool)preg_match('/^[a-f0-9-]{36}$/', record($id)['session_id'])], [0, true]);
World::$breakSave = true;
$id = buy(order());
check('un error al retener no rompe la compra', record($id)['state'], 'queued');
World::$breakSave = false;
run('order/send', decision('NVO'));
check('y se retiene al enviar', status($id), 'holded/csfm_analyzing');

class BrokenRecords extends MemoryRecords
{
    public function create(array $record): void { throw new \RuntimeException('sin conexión'); }
}
$order = order();
$om->create(StartAnalysis::class, ['analysis' => $om->create(Analysis::class, ['records' => new BrokenRecords()])])
    ->execute(new Observer(['order' => $order, 'quote' => new TestQuote(1)]));
$id = (int)$order->getId();
check('no se pudo encolar: queda retenido y avisa', [record($id), status($id), strpos(notes($id), 'no entró en la cola') !== false], [null, 'holded/csfm_analyzing', true]);
World::$responses['order/send'] = [decision('APA')];
$om->get(Analysis::class)->sync(World::$orders[$id]);
check('y se puede enviar a mano', status($id), 'processing/processing');

echo "Módulo Csfm_Payway\n";
/** Arma un pedido como lo deja el módulo Csfm_Payway. */
function payway_order(array $data = []): Order
{
    $order = order($data);
    $order->getPayment()->setMethod('csfm_payway')->setLastTransId('000000900-1a2b3c4d')->setCcDebugResponseBody(null)->setAdditionalInformation([
        'card' => 1, 'plan' => 13, 'state' => 'captured', 'payment_id' => '9000', 'reference' => '000000900-1a2b3c4d', 'payment_method_id' => 104,
        'card_name' => 'Mastercard Crédito', 'installments' => 3, 'bin' => '529991', 'last_four_digits' => '1234', 'cc_exp_month' => '08', 'cc_exp_year' => '30', 'ticket' => '7297',
    ]);
    return $order;
}
reset_world();
$id = buy(payway_order());
run('order/send', decision('NVO'));
$sent = end(World::$requests)[1]['Orders'][0];
check('datos de la tarjeta', $sent['Payments'], [[
    'Date' => '2026-12-30T18:00:00+00:00', 'Amount' => 12100.0, 'Type' => 1, 'QtyInstallments' => 3, 'CardBin' => '529991', 'CardEndNumber' => '1234',
    'CardType' => 2, 'CardExpirationDate' => '08/2030', 'CardHolderName' => 'ANA PEREZ', 'Nsu' => '7297',
]]);
check('ID de Payway', array_column($sent['CustomFields'], 'Value', 'Name'), ['GATEWAY' => 'csfm_payway', 'TRANSACTION_ID' => '9000']);
check('sin decisión no hay aviso', World::$decisions, []);
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
check('avisa la aprobación una vez, con la decisión guardada', World::$decisions, [[$id, true, 'done']]);
$id = buy(payway_order());
World::$decisions = [];
run('order/send', decision('RPA'));
check('avisa el rechazo', World::$decisions, [[$id, false, 'done']]);
$id = buy(payway_order());
World::$orders[$id]->unhold();
World::$decisions = [];
run('order/send', decision('RPA'));
check('liberado a mano: no avisa', World::$decisions, []);

$quote = new TestQuote(77);
$capture = static fn(array $card) => $om->get(CaptureCard::class)->execute(new Observer(['quote_id' => 77, 'card' => $card]));
$om->get(CaptureCard::class)->execute(new Observer(['payment_model' => new TestQuotePayment($quote), 'data' => new DataObject(['additional_data' => CARD])]));
$capture(['card_holder_name' => 'ANA M PEREZ', 'card_holder_doc_number' => '']);
check('los datos confirmados reemplazan y los vacíos no borran', $om->get(\Csfm\ClearSale\Model\CheckoutCard::class)->take(77), ['holder' => 'ANA M PEREZ', 'document' => '30123456']);

$id = buy(payway_order(['state' => 'payment_review', 'status' => 'payment_review']));
run('order/send');
check('pago sin confirmar: espera sin retener ni enviar', [record($id)['state'], status($id), World::$requests], ['waiting', 'payment_review/payment_review', []]);
check('tampoco se envía a mano ni acepta decisiones', [strpos($om->get(Analysis::class)->sync(World::$orders[$id]), 'confirmado') !== false, webhook(['ID' => "AR-000000$id", 'Status' => 'APA'])], [true, 409]);
World::$orders[$id]->setState('processing')->setStatus('processing');
run('order/send', decision('NVO'));
check('pago confirmado: se retiene y se envía con el titular', [record($id)['state'], status($id), end(World::$requests)[1]['Orders'][0]['Payments'][0]['CardHolderName'], end(World::$requests)[1]['Orders'][0]['SessionID'] !== ''], ['sent', 'holded/csfm_analyzing', 'ANA PEREZ', true]);
$id = buy(payway_order(['state' => 'payment_review', 'status' => 'payment_review']));
World::$orders[$id]->setState('processing')->setStatus('processing');
$om->get(\Csfm\ClearSale\Observer\PaymentConfirmed::class)->execute(new Observer(['order' => World::$orders[$id]]));
check('aviso de pago confirmado: retiene sin esperar al cron', [record($id)['state'], status($id)], ['queued', 'holded/csfm_analyzing']);
run('order/send', decision('NVO'));
$id = buy(payway_order(['state' => 'payment_review', 'status' => 'payment_review']));
World::$records[$id]['attempt'] = 600;
run('order/send');
check('espera agotada', record($id)['state'], 'failed');
World::$orders[$id]->setState('processing')->setStatus('processing');
$om->get(\Csfm\ClearSale\Observer\PaymentConfirmed::class)->execute(new Observer(['order' => World::$orders[$id]]));
check('pago confirmado después: se retiene y se envía', [record($id)['state'], status($id)], ['queued', 'holded/csfm_analyzing']);
run('order/send', decision('NVO'));
$id = buy(payway_order(['state' => 'payment_review', 'status' => 'payment_review']));
World::$orders[$id]->setState('canceled')->setStatus('canceled');
run('order/send');
check('pago inexistente: no se envía y se borra el titular', [record($id)['state'], record($id)['card'], in_array('order/send', array_column(World::$requests, 0), true)], ['skipped', null, false]);
$id = buy(payway_order());
run('order/send', decision('NVO'));
World::$orders[$id]->unhold();
World::$orders[$id]->getPayment()->setAdditionalInformation('state', 'authorized');
webhook(['ID' => "AR-000000$id", 'Status' => 'APA']);
check('liberado a mano y sin cobrar: lo avisa', strpos(notes($id), 'autorizado pero sin cobrar') !== false, true);
$id = buy(payway_order());
World::$records[$id]['managed_status'] = null; // Corte entre guardar el pedido y anotarlo.
run('order/send', decision('APA'));
check('un corte al retener no deja el pedido trabado', status($id), 'processing/processing');
reset_world(['passive' => '1']);
$id = buy(payway_order());
run('order/send', decision('APA'));
check('modo pasivo: no avisa', World::$decisions, []);

echo $failures ? "$failures con error\n" : "Todo correcto\n";
exit($failures ? 1 : 0);
