<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Acceso a la tabla csfm_analysis.
 *
 * El análisis vive fuera del pedido para que guardarlo no pise cambios de otros módulos, y al revés.
 */
class Records
{
    private const TABLE = 'csfm_analysis';

    private ResourceConnection $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    public function find(int $orderId): ?array
    {
        $select = $this->connection()->select()->from($this->table())->where('order_id = ?', $orderId);
        return $this->connection()->fetchRow($select) ?: null;
    }

    /** ClearSale puede devolver el ID en mayúsculas: la columna no distingue. */
    public function findByReference(string $reference): ?array
    {
        $select = $this->connection()->select()->from($this->table())
            ->where('reference = ?', $reference)->order('order_id DESC')->limit(1);
        return $this->connection()->fetchRow($select) ?: null;
    }

    public function create(array $record): void
    {
        $this->connection()->insertOnDuplicate($this->table(), $record);
    }

    public function update(int $orderId, array $fields): void
    {
        $this->connection()->update($this->table(), $fields, ['order_id = ?' => $orderId]);
    }

    /** @return int[] Pedidos con una tarea pendiente. */
    public function due(int $limit): array
    {
        $select = $this->connection()->select()->from($this->table(), 'order_id')
            ->where('next_run > 0')->where('next_run <= ?', time())->order('next_run')->limit($limit);
        return array_map('intval', $this->connection()->fetchCol($select));
    }

    public function forgetCards(int $days): void
    {
        $this->connection()->update(
            $this->table(),
            ['card' => null],
            ['card IS NOT NULL', 'created_at < ?' => gmdate('Y-m-d H:i:s', time() - $days * 86400)]
        );
    }

    private function connection()
    {
        return $this->resource->getConnection('sales');
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE, 'sales');
    }
}
