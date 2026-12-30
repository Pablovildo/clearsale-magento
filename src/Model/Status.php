<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

/**
 * Códigos de estado de ClearSale.
 */
class Status
{
    public const ANALYZING = 'analyzing';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const ERROR = 'error';

    private const GROUPS = [
        'NVO' => self::ANALYZING,
        'AMA' => self::ANALYZING,
        'APG' => self::ANALYZING,
        'APA' => self::APPROVED,
        'APM' => self::APPROVED,
        'RPM' => self::REJECTED,
        'RPA' => self::REJECTED,
        'RPP' => self::REJECTED,
        'SUS' => self::REJECTED,
        'FRD' => self::REJECTED,
        'CAN' => self::REJECTED,
        'ERR' => self::ERROR,
    ];

    public static function group(string $code): ?string
    {
        return self::GROUPS[$code] ?? null;
    }

    public static function isFinal(string $code): bool
    {
        return in_array(self::group($code), [self::APPROVED, self::REJECTED], true);
    }

    public static function label(string $code): string
    {
        $labels = [
            'NVO' => __('Pedido recibido'),
            'AMA' => __('En análisis manual'),
            'APG' => __('Aprobado en la primera etapa, en espera del pago'),
            'APA' => __('Aprobado automáticamente'),
            'APM' => __('Aprobado por un analista'),
            'RPM' => __('Rechazado: no se pudo contactar al cliente'),
            'RPA' => __('Rechazado automáticamente por riesgo alto'),
            'RPP' => __('Rechazado por política'),
            'SUS' => __('Rechazado por sospecha de fraude'),
            'FRD' => __('Fraude confirmado'),
            'CAN' => __('El cliente pidió cancelar'),
            'ERR' => __('Error de integración'),
        ];
        return (string)($labels[$code] ?? $code);
    }
}
