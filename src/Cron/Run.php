<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Cron;

use Csfm\ClearSale\Model\Analysis;

/**
 * Envía, reintenta y consulta los pedidos pendientes.
 */
class Run
{
    private Analysis $analysis;

    public function __construct(Analysis $analysis)
    {
        $this->analysis = $analysis;
    }

    public function execute(): void
    {
        $this->analysis->runDue();
    }
}
