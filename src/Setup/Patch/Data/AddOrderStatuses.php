<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Setup\Patch\Data;

use Csfm\ClearSale\Model\Analysis;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Sales\Model\Order;

/**
 * Estados propios dentro de la retención de Magento.
 */
class AddOrderStatuses implements DataPatchInterface
{
    private const STATUSES = [
        // En el panel => lo que ve el cliente, que no tiene por qué leer una acusación de fraude.
        Analysis::STATUS_ANALYZING => ['En análisis de fraude', 'En revisión'],
        Analysis::STATUS_REJECTED => ['Rechazado por fraude', 'No aprobado'],
    ];

    private ModuleDataSetupInterface $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $db = $this->setup->getConnection();
        $stores = $db->fetchCol(
            $db->select()->from($this->setup->getTable('store'), 'store_id')->where('store_id > 0')
        );
        foreach (self::STATUSES as $status => [$label, $publicLabel]) {
            $db->insertOnDuplicate(
                $this->setup->getTable('sales_order_status'),
                ['status' => $status, 'label' => $label]
            );
            $db->insertOnDuplicate($this->setup->getTable('sales_order_status_state'), [
                'status' => $status,
                'state' => Order::STATE_HOLDED,
                'is_default' => 0,
                'visible_on_front' => 1,
            ]);
            foreach ($stores as $storeId) {
                $db->insertOnDuplicate(
                    $this->setup->getTable('sales_order_status_label'),
                    ['status' => $status, 'store_id' => $storeId, 'label' => $publicLabel]
                );
            }
        }
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
