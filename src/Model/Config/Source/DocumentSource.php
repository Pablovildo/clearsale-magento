<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class DocumentSource implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => '', 'label' => __('DNI del titular de la tarjeta')],
            ['value' => 'customer_taxvat', 'label' => __('Número de IVA/impuesto del cliente (taxvat)')],
            ['value' => 'billing_vat_id', 'label' => __('Número de IVA de la dirección de facturación (vat_id)')],
        ];
    }
}
