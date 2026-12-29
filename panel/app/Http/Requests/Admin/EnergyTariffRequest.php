<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class EnergyTariffRequest extends FormRequest
{
    /** ISO 4217 monetary codes. Keep validation independent of the optional intl extension. */
    private const string CODES = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD '
        .'CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF '
        .'IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN '
        .'NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL '
        .'THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'target' => ['required', 'string', 'regex:/\A(node|location):[a-f0-9-]{36}\z/'],
            'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'currency' => ['required', 'string', 'size:3', Rule::in(explode(' ', self::CODES))],
            'price' => ['required', 'regex:/\A\d{1,12}(\.\d{1,6})?\z/'],
            'vat' => ['required', 'regex:/\A\d{1,3}(\.\d{1,6})?\z/', 'numeric', 'between:0,100'],
            'inclusive' => ['required', 'boolean'],
            'billing_day' => ['required', 'integer', 'between:1,28'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
