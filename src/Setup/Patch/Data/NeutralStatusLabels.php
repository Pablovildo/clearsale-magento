<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Setup\Patch\Data;

use Csfm\ClearSale\Model\Analysis;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Nombres neutros para los estados.
 *
 * Una vista de tienda creada después de instalar el módulo muestra al cliente el nombre general,
 * y no tiene por qué leer una acusación de fraude.
 */
class NeutralStatusLabels implements DataPatchInterface
{
    private ModuleDataSetupInterface $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $labels = [
            Analysis::STATUS_ANALYZING => ['En análisis de fraude', 'En revisión'],
            Analysis::STATUS_REJECTED => ['Rechazado por fraude', 'No aprobado'],
        ];
        foreach ($labels as $status => [$old, $new]) {
            // Si el comercio lo cambió, se respeta.
            $this->setup->getConnection()->update(
                $this->setup->getTable('sales_order_status'),
                ['label' => $new],
                ['status = ?' => $status, 'label = ?' => $old]
            );
        }
        return $this;
    }

    public static function getDependencies(): array
    {
        return [AddOrderStatuses::class];
    }

    public function getAliases(): array
    {
        return [];
    }
}
