<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Environment implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'sandbox', 'label' => __('Pruebas (sandbox)')],
            ['value' => 'production', 'label' => __('Producción')],
        ];
    }
}
