<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

/** The countries an invoice can be addressed to, and the kind of tax number Stripe expects from each. */
final class BillingCountries
{
    /** @var array<string, string> */
    public const array NAMES = [
        'AF' => 'Afghanistan', 'AX' => 'Åland Islands', 'AL' => 'Albania', 'DZ' => 'Algeria', 'AD' => 'Andorra', 'AO' => 'Angola', 'AI' => 'Anguilla',
        'AG' => 'Antigua and Barbuda', 'AR' => 'Argentina', 'AM' => 'Armenia', 'AW' => 'Aruba', 'AU' => 'Australia', 'AT' => 'Austria',
        'AZ' => 'Azerbaijan', 'BS' => 'Bahamas', 'BH' => 'Bahrain', 'BD' => 'Bangladesh', 'BB' => 'Barbados', 'BY' => 'Belarus', 'BE' => 'Belgium',
        'BZ' => 'Belize', 'BJ' => 'Benin', 'BM' => 'Bermuda', 'BT' => 'Bhutan', 'BO' => 'Bolivia', 'BA' => 'Bosnia and Herzegovina',
        'BW' => 'Botswana', 'BR' => 'Brazil', 'VG' => 'British Virgin Islands', 'BN' => 'Brunei', 'BG' => 'Bulgaria', 'BF' => 'Burkina Faso',
        'BI' => 'Burundi', 'KH' => 'Cambodia', 'CM' => 'Cameroon', 'CA' => 'Canada', 'CV' => 'Cape Verde', 'BQ' => 'Caribbean Netherlands',
        'KY' => 'Cayman Islands', 'CF' => 'Central African Republic', 'TD' => 'Chad', 'CL' => 'Chile', 'CN' => 'China', 'CO' => 'Colombia',
        'KM' => 'Comoros', 'CD' => 'Congo (Democratic Republic)', 'CG' => 'Congo (Republic)', 'CK' => 'Cook Islands', 'CR' => 'Costa Rica',
        'CI' => 'Côte d’Ivoire', 'HR' => 'Croatia', 'CW' => 'Curaçao', 'CY' => 'Cyprus', 'CZ' => 'Czechia', 'DK' => 'Denmark', 'DJ' => 'Djibouti',
        'DM' => 'Dominica', 'DO' => 'Dominican Republic', 'EC' => 'Ecuador', 'EG' => 'Egypt', 'SV' => 'El Salvador', 'GQ' => 'Equatorial Guinea',
        'ER' => 'Eritrea', 'EE' => 'Estonia', 'SZ' => 'Eswatini', 'ET' => 'Ethiopia', 'FK' => 'Falkland Islands', 'FO' => 'Faroe Islands',
        'FJ' => 'Fiji', 'FI' => 'Finland', 'FR' => 'France', 'GF' => 'French Guiana', 'PF' => 'French Polynesia', 'GA' => 'Gabon', 'GM' => 'Gambia',
        'GE' => 'Georgia', 'DE' => 'Germany', 'GH' => 'Ghana', 'GI' => 'Gibraltar', 'GR' => 'Greece', 'GL' => 'Greenland', 'GD' => 'Grenada',
        'GP' => 'Guadeloupe', 'GU' => 'Guam', 'GT' => 'Guatemala', 'GG' => 'Guernsey', 'GN' => 'Guinea', 'GW' => 'Guinea-Bissau', 'GY' => 'Guyana',
        'HT' => 'Haiti', 'HN' => 'Honduras', 'HK' => 'Hong Kong', 'HU' => 'Hungary', 'IS' => 'Iceland', 'IN' => 'India', 'ID' => 'Indonesia',
        'IQ' => 'Iraq', 'IE' => 'Ireland', 'IM' => 'Isle of Man', 'IL' => 'Israel', 'IT' => 'Italy', 'JM' => 'Jamaica', 'JP' => 'Japan',
        'JE' => 'Jersey', 'JO' => 'Jordan', 'KZ' => 'Kazakhstan', 'KE' => 'Kenya', 'KI' => 'Kiribati', 'XK' => 'Kosovo', 'KW' => 'Kuwait',
        'KG' => 'Kyrgyzstan', 'LA' => 'Laos', 'LV' => 'Latvia', 'LB' => 'Lebanon', 'LS' => 'Lesotho', 'LR' => 'Liberia', 'LY' => 'Libya',
        'LI' => 'Liechtenstein', 'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'MO' => 'Macao', 'MG' => 'Madagascar', 'MW' => 'Malawi',
        'MY' => 'Malaysia', 'MV' => 'Maldives', 'ML' => 'Mali', 'MT' => 'Malta', 'MQ' => 'Martinique', 'MR' => 'Mauritania', 'MU' => 'Mauritius',
        'YT' => 'Mayotte', 'MX' => 'Mexico', 'MD' => 'Moldova', 'MC' => 'Monaco', 'MN' => 'Mongolia', 'ME' => 'Montenegro', 'MS' => 'Montserrat',
        'MA' => 'Morocco', 'MZ' => 'Mozambique', 'MM' => 'Myanmar', 'NA' => 'Namibia', 'NR' => 'Nauru', 'NP' => 'Nepal', 'NL' => 'Netherlands',
        'NC' => 'New Caledonia', 'NZ' => 'New Zealand', 'NI' => 'Nicaragua', 'NE' => 'Niger', 'NG' => 'Nigeria', 'NU' => 'Niue',
        'MK' => 'North Macedonia', 'NO' => 'Norway', 'OM' => 'Oman', 'PK' => 'Pakistan', 'PS' => 'Palestinian Territories', 'PA' => 'Panama',
        'PG' => 'Papua New Guinea', 'PY' => 'Paraguay', 'PE' => 'Peru', 'PH' => 'Philippines', 'PL' => 'Poland', 'PT' => 'Portugal',
        'PR' => 'Puerto Rico', 'QA' => 'Qatar', 'RE' => 'Réunion', 'RO' => 'Romania', 'RU' => 'Russia', 'RW' => 'Rwanda', 'WS' => 'Samoa',
        'SM' => 'San Marino', 'ST' => 'São Tomé and Príncipe', 'SA' => 'Saudi Arabia', 'SN' => 'Senegal', 'RS' => 'Serbia', 'SC' => 'Seychelles',
        'SL' => 'Sierra Leone', 'SG' => 'Singapore', 'SX' => 'Sint Maarten', 'SK' => 'Slovakia', 'SI' => 'Slovenia', 'SB' => 'Solomon Islands',
        'SO' => 'Somalia', 'ZA' => 'South Africa', 'KR' => 'South Korea', 'SS' => 'South Sudan', 'ES' => 'Spain', 'LK' => 'Sri Lanka',
        'BL' => 'St Barthélemy', 'SH' => 'St Helena', 'KN' => 'St Kitts and Nevis', 'LC' => 'St Lucia', 'MF' => 'St Martin',
        'PM' => 'St Pierre and Miquelon', 'VC' => 'St Vincent and the Grenadines', 'SD' => 'Sudan', 'SR' => 'Suriname', 'SE' => 'Sweden',
        'CH' => 'Switzerland', 'TW' => 'Taiwan', 'TJ' => 'Tajikistan', 'TZ' => 'Tanzania', 'TH' => 'Thailand', 'TL' => 'Timor-Leste', 'TG' => 'Togo',
        'TO' => 'Tonga', 'TT' => 'Trinidad and Tobago', 'TN' => 'Tunisia', 'TR' => 'Türkiye', 'TM' => 'Turkmenistan',
        'TC' => 'Turks and Caicos Islands', 'TV' => 'Tuvalu', 'UG' => 'Uganda', 'UA' => 'Ukraine', 'AE' => 'United Arab Emirates',
        'GB' => 'United Kingdom', 'US' => 'United States', 'UY' => 'Uruguay', 'VI' => 'US Virgin Islands', 'UZ' => 'Uzbekistan', 'VU' => 'Vanuatu',
        'VA' => 'Vatican City', 'VE' => 'Venezuela', 'VN' => 'Vietnam', 'WF' => 'Wallis and Futuna', 'YE' => 'Yemen', 'ZM' => 'Zambia',
        'ZW' => 'Zimbabwe',
    ];

    /** @var array<string, string> the number a business there puts on an invoice, where Stripe takes one */
    private const array TAX_TYPES = [
        'AD' => 'ad_nrt', 'AE' => 'ae_trn', 'AR' => 'ar_cuit', 'AT' => 'eu_vat', 'AU' => 'au_abn', 'BE' => 'eu_vat', 'BG' => 'eu_vat',
        'BR' => 'br_cnpj', 'CA' => 'ca_gst_hst', 'CH' => 'ch_vat', 'CL' => 'cl_tin', 'CN' => 'cn_tin', 'CO' => 'co_nit', 'CR' => 'cr_tin',
        'CY' => 'eu_vat', 'CZ' => 'eu_vat', 'DE' => 'eu_vat', 'DK' => 'eu_vat', 'EC' => 'ec_ruc', 'EE' => 'eu_vat', 'ES' => 'eu_vat',
        'FI' => 'eu_vat', 'FR' => 'eu_vat', 'GB' => 'gb_vat', 'GE' => 'ge_vat', 'GR' => 'eu_vat', 'HK' => 'hk_br', 'HR' => 'eu_vat', 'HU' => 'eu_vat',
        'ID' => 'id_npwp', 'IE' => 'eu_vat', 'IL' => 'il_vat', 'IM' => 'gb_vat', 'IN' => 'in_gst', 'IS' => 'is_vat', 'IT' => 'eu_vat',
        'JP' => 'jp_trn', 'KE' => 'ke_pin', 'KR' => 'kr_brn', 'LI' => 'li_vat', 'LT' => 'eu_vat', 'LU' => 'eu_vat', 'LV' => 'eu_vat',
        'MC' => 'eu_vat', 'MT' => 'eu_vat', 'MX' => 'mx_rfc', 'MY' => 'my_sst', 'NG' => 'ng_tin', 'NL' => 'eu_vat', 'NO' => 'no_vat',
        'NZ' => 'nz_gst', 'OM' => 'om_vat', 'PE' => 'pe_ruc', 'PH' => 'ph_tin', 'PL' => 'eu_vat', 'PT' => 'eu_vat', 'RO' => 'eu_vat',
        'RS' => 'rs_pib', 'SA' => 'sa_vat', 'SE' => 'eu_vat', 'SG' => 'sg_gst', 'SI' => 'eu_vat', 'SK' => 'eu_vat', 'TH' => 'th_vat',
        'TR' => 'tr_tin', 'TW' => 'tw_vat', 'UA' => 'ua_vat', 'US' => 'us_ein', 'UY' => 'uy_ruc', 'VN' => 'vn_tin', 'ZA' => 'za_vat',
    ];

    public static function taxType(string $country, string $number): ?string
    {
        // Northern Ireland trades with the EU under its own prefix.
        return $country === 'GB' && str_starts_with($number, 'XI') ? 'eu_vat' : self::TAX_TYPES[$country] ?? null;
    }

    /** As Stripe wants it. UK numbers are often written without their GB, which Stripe refuses. */
    public static function taxNumber(string $country, string $number): string
    {
        $number = strtoupper((string) preg_replace('/\s+/', '', $number));

        return self::taxType($country, $number) === 'gb_vat' && preg_match('/^\d{9}(\d{3})?$/', $number) === 1 ? "GB{$number}" : $number;
    }
}
