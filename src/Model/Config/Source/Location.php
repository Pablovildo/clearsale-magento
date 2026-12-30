<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Location implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'USA', 'label' => 'USA'],
            ['value' => 'BRA', 'label' => 'BRA'],
        ];
    }
}
