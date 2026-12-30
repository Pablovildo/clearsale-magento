<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

/**
 * Separa un teléfono en país, área y número.
 */
class Phone
{
    /** Magento no trae los prefijos telefónicos. Para otros países se envía solo el número. */
    private const CALLING_CODES = [
        'AR' => '54', 'BO' => '591', 'BR' => '55', 'CA' => '1', 'CL' => '56', 'CO' => '57', 'CR' => '506',
        'EC' => '593', 'ES' => '34', 'MX' => '52', 'PA' => '507', 'PE' => '51', 'PY' => '595', 'US' => '1',
        'UY' => '598', 'VE' => '58',
    ];

    /** Áreas argentinas de tres dígitos. La 11 tiene dos y el resto, cuatro. */
    private const AR_AREAS_3 = '220|221|223|230|236|237|249|260|261|263|264|266|280|291|294|297|298|299|336|341|342|343|345|348|351|353|358|362|364|370|376|379|380|381|383|385|387|388';

    /** Comienzo de los números con área de cuatro dígitos. Fuente: libphonenumber, de Google. */
    private const AR_AREAS_4 = '2(?:[23]02|6(?:[25]|4(?:64|[78]))|9(?:[02356]|4(?:[0268]|5[2-6])|72|8[23]))'
        . '|3(?:3[28]|4(?:[04679]|3(?:5(?:4[0-25689]|[56])|[78])|5(?:4[46]|8)|8[2379])|5(?:[2467]|3[237]|8(?:[23]|4(?:[45]|60)|5(?:4[0-39]|5|64)))|7[1-578]|8(?:[2469]|3[278]|5(?:4(?:4|5[13-7]|6[89])|[56][46]|[78])|7[378]|8(?:6[3-6]|[78])))'
        . '|2(?:2[24-9]|3[1-59]|47)|3(?:4(?:36|5[56])|8(?:[38]5|76))[4-6]';

    public static function parse(string $phone, string $country): array
    {
        $number = (string)preg_replace('/\D/', '', $phone);
        if ($number === '') {
            return [];
        }
        $calling = self::CALLING_CODES[$country] ?? '';
        $plus = strpos(trim($phone), '+') === 0 || strpos($number, '00') === 0;
        $number = (string)preg_replace('/^00/', '', $number);

        if ($plus && ($calling === '' || strpos($number, $calling) !== 0)) {
            return self::result('', '', $number); // Teléfono de otro país.
        }
        if ($plus) {
            $number = substr($number, strlen($calling));
        }
        if ($country === 'AR') {
            return self::argentina($number);
        }
        if (in_array($country, ['US', 'CA'], true)) {
            $number = (string)preg_replace('/^1(\d{10})$/', '$1', $number);
            return self::result($calling, substr($number, 0, 3), substr($number, 3));
        }
        if ($country === 'BR') {
            return self::result($calling, substr($number, 0, 2), substr($number, 2));
        }
        return self::result($calling, '', $number);
    }

    /** Lleva cualquier forma usual (0, 15, 54, 9) a los diez dígitos nacionales. */
    private static function argentina(string $number): array
    {
        if (strlen($number) > 10) {
            $number = (string)preg_replace('/^54(?=\d{10,11}$)/', '', $number);
        }
        $number = (string)preg_replace('/^0/', '', $number);
        $number = (string)preg_replace('/^9(\d{10})$/', '$1', $number);
        $area = '(11|' . self::AR_AREAS_3 . ')';
        if (strlen($number) === 12) {
            // El 15 marca dónde termina el área.
            if (preg_match("/^{$area}15(\\d{7,8})$/", $number, $match)) {
                return self::result('54', $match[1], $match[2]);
            }
            $number = (string)preg_replace('/^([23]\d{3})15(\d{6})$/', '$1$2', $number);
            return self::result('54', '', $number);
        }
        if (strlen($number) === 10
            && !preg_match('/^(?:' . self::AR_AREAS_4 . ')/', $number)
            && preg_match("/^{$area}(\\d+)$/", $number, $match)
        ) {
            return self::result('54', $match[1], $match[2]);
        }
        // ClearSale admite tres dígitos de área: con cuatro, va todo en el número.
        return self::result('54', '', $number);
    }

    private static function result(string $calling, string $area, string $number): array
    {
        $data = ['Type' => 0, 'AreaCode' => $area, 'Number' => $number];
        if ($calling !== '') {
            $data['CountryCode'] = $calling;
        }
        return [$data];
    }
}
