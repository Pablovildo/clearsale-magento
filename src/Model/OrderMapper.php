<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;

/**
 * Convierte un pedido de Magento al formato de ClearSale.
 *
 * Los datos opcionales que faltan se omiten: no se inventan.
 */
class OrderMapper
{
    /** ClearSale exige provincia y código postal. */
    private const NO_STATE = 'XX';
    private const NO_ZIP = '00000000';

    private const AR_STATES = [
        'buenos aires' => 'B', 'provincia de buenos aires' => 'B', 'ciudad autonoma de buenos aires' => 'C',
        'capital federal' => 'C', 'caba' => 'C', 'catamarca' => 'K', 'chaco' => 'H', 'chubut' => 'U',
        'cordoba' => 'X', 'corrientes' => 'W', 'entre rios' => 'E', 'formosa' => 'P', 'jujuy' => 'Y',
        'la pampa' => 'L', 'la rioja' => 'F', 'mendoza' => 'M', 'misiones' => 'N', 'neuquen' => 'Q',
        'rio negro' => 'R', 'salta' => 'A', 'san juan' => 'J', 'san luis' => 'D', 'santa cruz' => 'Z',
        'santa fe' => 'S', 'santiago del estero' => 'G', 'tierra del fuego' => 'V', 'tucuman' => 'T',
    ];

    private Config $config;
    private PaywayPayment $payment;
    private CategoryCollectionFactory $categories;

    public function __construct(Config $config, PaywayPayment $payment, CategoryCollectionFactory $categories)
    {
        $this->config = $config;
        $this->payment = $payment;
        $this->categories = $categories;
    }

    public function reference(Order $order): string
    {
        return $this->config->get('reference_prefix', (int)$order->getStoreId()) . $order->getIncrementId();
    }

    /**
     * Los importes van en la moneda base, que es la que cobra el módulo de Payway.
     *
     * @param array $record Fila de csfm_analysis
     * @param array $card Titular y documento
     */
    public function map(Order $order, array $record, array $card): array
    {
        $date = gmdate('Y-m-d\TH:i:sP', strtotime($order->getCreatedAt() . ' UTC') ?: time());
        $items = [];
        $totalItems = 0.0;
        foreach ($order->getAllVisibleItems() as $item) {
            $total = $this->itemTotal($item);
            $quantity = (float)$item->getQtyOrdered();
            $totalItems += $total;
            $items[] = array_filter([
                'ProductId' => mb_substr((string)$item->getSku(), 0, 50),
                'ProductTitle' => mb_substr((string)$item->getName(), 0, 150),
                'Price' => round($quantity > 0 ? $total / $quantity : $total, 4),
                'Quantity' => max(1, (int)ceil($quantity)),
                'Category' => $this->category($item),
            ], static function ($value): bool {
                return $value !== '';
            });
        }

        $billing = $order->getBillingAddress();
        $document = $this->document($order, $billing, $card);
        // ClearSale responde error 500 si recibe un nombre que no conoce.
        $custom = [];
        // Csfm_Payway guarda el ID de Payway aparte: si confirmó el pago más tarde, la transacción lleva su referencia.
        $transactionId = $order->getPayment()->getAdditionalInformation('payment_id') ?: $order->getPayment()->getLastTransId();
        foreach ([
            'GATEWAY' => (string)$order->getPayment()->getMethod(),
            'TRANSACTION_ID' => (string)$transactionId,
        ] as $name => $value) {
            if ($value !== '') {
                $custom[] = ['Name' => $name, 'Value' => $value, 'Type' => 1];
            }
        }

        return [
            'ID' => (string)$record['reference'],
            'Date' => $date,
            'Email' => (string)$order->getCustomerEmail(),
            'TotalItems' => round($totalItems, 4),
            'TotalOrder' => round((float)$order->getBaseGrandTotal(), 4),
            'TotalShipping' => round(
                (float)$order->getBaseShippingInclTax() - (float)$order->getBaseShippingDiscountAmount(),
                4
            ),
            'Currency' => (string)$order->getBaseCurrencyCode(),
            'IP' => $this->ip($order),
            'Origin' => 'Website',
            'Obs' => 'Magento #' . $order->getIncrementId(),
            'Payments' => [$this->payment->map($order->getPayment(), $card, $date)],
            'BillingData' => $this->person($order, $billing, $document),
            'ShippingData' => $this->person($order, $order->getShippingAddress() ?: $billing, $document),
            'Items' => $items,
            'CustomFields' => $custom,
            'SessionID' => (string)$record['session_id'],
            'Reanalysis' => $record['known'] === Analysis::ACCEPTED,
        ];
    }

    /** Lo cobrado por la línea, con impuestos y descuentos. */
    private function itemTotal(Item $item): float
    {
        $lines = [$item];
        if ($item->getChildrenItems() && $item->isChildrenCalculated()) {
            $lines = $item->getChildrenItems(); // Paquete con precio por componente.
        }
        $total = 0.0;
        foreach ($lines as $line) {
            $total += (float)$line->getBaseRowTotal()
                + (float)$line->getBaseTaxAmount()
                + (float)$line->getBaseDiscountTaxCompensationAmount()
                + (float)$line->getBaseWeeeTaxAppliedRowAmnt()
                - (float)$line->getBaseDiscountAmount();
        }
        return $total;
    }

    /** Categoría más específica del producto. */
    private function category(Item $item): string
    {
        $product = $item->getProduct();
        $ids = $product ? $product->getCategoryIds() : [];
        if (!$ids) {
            return '';
        }
        $category = $this->categories->create()
            ->setStoreId((int)$item->getStoreId())
            ->addAttributeToSelect('name')
            ->addIdFilter($ids)
            ->addAttributeToFilter('level', ['gt' => 1])
            ->setOrder('level', 'DESC')
            ->setPageSize(1)
            ->getFirstItem();
        return mb_substr((string)$category->getName(), 0, 200);
    }

    private function document(Order $order, Address $billing, array $card): string
    {
        $source = $this->config->get('document_source', (int)$order->getStoreId());
        $value = '';
        if ($source === 'customer_taxvat') {
            $value = (string)$order->getCustomerTaxvat();
        } elseif ($source === 'billing_vat_id') {
            $value = (string)$billing->getVatId();
        }
        $value = (string)preg_replace('/[^0-9A-Za-z]/', '', $value);
        return $value !== '' ? $value : (string)($card['document'] ?? '');
    }

    private function person(Order $order, Address $address, string $document): array
    {
        $email = (string)$order->getCustomerEmail();
        $country = (string)$address->getCountryId();
        $name = $this->name($address);
        $street = array_values(array_filter(array_map('trim', (array)$address->getStreet())));
        $billing = $order->getBillingAddress();

        $person = [
            'ID' => $order->getCustomerId()
                ? (string)$order->getCustomerId()
                : 'guest-' . substr(hash('sha256', strtolower($email)), 0, 12),
            'Type' => 1,
            'Name' => $name,
            'Email' => $email,
            'LegalDocument' => $document,
            'Address' => [
                'AddressLine1' => mb_substr((string)array_shift($street), 0, 250),
                'AddressLine2' => mb_substr(implode(', ', $street), 0, 250),
                'City' => mb_substr((string)$address->getCity(), 0, 150),
                'State' => $this->state($address, $country),
                'ZipCode' => mb_substr(trim((string)$address->getPostcode()), 0, 10) ?: self::NO_ZIP,
                'Country' => $country,
            ],
            'Phones' => Phone::parse((string)($address->getTelephone() ?: $billing->getTelephone()), $country),
        ];
        // Quien recibe puede ser otra persona: no se le asigna el documento del comprador.
        $isBuyer = mb_strtolower($name) === mb_strtolower($this->name($billing));
        if ($document === '' || !$isBuyer) {
            unset($person['LegalDocument']);
        }
        return $person;
    }

    private function name(Address $address): string
    {
        $parts = array_filter(array_map('trim', [
            (string)$address->getFirstname(),
            (string)$address->getMiddlename(),
            (string)$address->getLastname(),
        ]));
        return mb_substr(implode(' ', $parts) ?: (string)$address->getCompany(), 0, 500);
    }

    /** Magento guarda el código como AR-B, o texto libre si el país no tiene provincias cargadas. */
    private function state(Address $address, string $country): string
    {
        $code = trim((string)$address->getRegionCode());
        $region = trim((string)$address->getRegion());
        if ($country === 'AR') {
            $code = (string)preg_replace('/^AR-/i', '', $code);
            if (preg_match('/^[A-Z]$/i', $code)) {
                return strtoupper($code);
            }
            $plain = strtr(mb_strtolower($region), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
            return self::AR_STATES[$plain] ?? self::NO_STATE;
        }
        $code = (string)preg_replace('/^' . preg_quote($country, '/') . '-/i', '', $code);
        return $code !== '' ? $code : ($region !== '' ? $region : self::NO_STATE);
    }

    /** Detrás de un proxy, Magento puede guardar la IP interna: ahí vale la que informó el proxy. */
    private function ip(Order $order): string
    {
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $ip = (string)$order->getRemoteIp();
        if (!filter_var($ip, FILTER_VALIDATE_IP, $public)) {
            foreach (explode(',', (string)$order->getXForwardedFor()) as $candidate) {
                if (filter_var(trim($candidate), FILTER_VALIDATE_IP, $public)) {
                    return trim($candidate);
                }
            }
        }
        return $ip;
    }
}
