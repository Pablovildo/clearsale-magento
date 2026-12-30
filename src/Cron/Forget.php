<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Cron;

use Csfm\ClearSale\Model\Records;

/**
 * Borra el titular y el documento de los pedidos que nunca se pudieron enviar.
 */
class Forget
{
    private const MAX_DAYS = 7;

    private Records $records;

    public function __construct(Records $records)
    {
        $this->records = $records;
    }

    public function execute(): void
    {
        $this->records->forgetCards(self::MAX_DAYS);
    }
}
