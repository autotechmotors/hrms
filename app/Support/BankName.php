<?php

namespace App\Support;

/**
 * Bank name for an IFSC, used when a sheet or a saved account has the account and IFSC but no bank name.
 * The first four letters of an IFSC are the bank.
 */
class BankName
{
    /** @var array<string, string> */
    private const BANKS = [
        'SBIN' => 'State Bank of India',
        'BARB' => 'Bank of Baroda',
        'PUNB' => 'Punjab National Bank',
        'CNRB' => 'Canara Bank',
        'UBIN' => 'Union Bank of India',
        'BKID' => 'Bank of India',
        'CBIN' => 'Central Bank of India',
        'IOBA' => 'Indian Overseas Bank',
        'UCBA' => 'UCO Bank',
        'IDIB' => 'Indian Bank',
        'MAHB' => 'Bank of Maharashtra',
        'PSIB' => 'Punjab & Sind Bank',
        'IBKL' => 'IDBI Bank',
        'HDFC' => 'HDFC Bank',
        'ICIC' => 'ICICI Bank',
        'UTIB' => 'Axis Bank',
        'KKBK' => 'Kotak Mahindra Bank',
        'YESB' => 'Yes Bank',
        'INDB' => 'IndusInd Bank',
        'FDRL' => 'Federal Bank',
        'BDBL' => 'Bandhan Bank',
        'KARB' => 'Karnataka Bank',
        'KVBL' => 'Karur Vysya Bank',
        'SIBL' => 'South Indian Bank',
        'TMBL' => 'Tamilnad Mercantile Bank',
        'CIUB' => 'City Union Bank',
        'DCBL' => 'DCB Bank',
        'RATN' => 'RBL Bank',
        'IDFB' => 'IDFC FIRST Bank',
        'AUBL' => 'AU Small Finance Bank',
        'ESFB' => 'Equitas Small Finance Bank',
        'UJVN' => 'Ujjivan Small Finance Bank',
        'JIOP' => 'Jio Payments Bank',
        'AIRP' => 'Airtel Payments Bank',
        'IPOS' => 'India Post Payments Bank',
        'PYTM' => 'Paytm Payments Bank',
        'CITI' => 'Citibank',
        'HSBC' => 'HSBC',
        'SCBL' => 'Standard Chartered Bank',
        'GSCB' => 'Gujarat State Co-operative Bank',
        'ABHY' => 'Abhyudaya Co-operative Bank',
        'SVCB' => 'SVC Co-operative Bank',
        'COSB' => 'Cosmos Co-operative Bank',
        'SRCB' => 'Saraswat Co-operative Bank',
        // Co-operative banks whose IFSC code is not a short form of the name.
        'SDCB' => 'Surat District Co-operative Bank',
        'KCCB' => 'Kalupur Commercial Co-operative Bank',
        'VARA' => 'Varachha Co-operative Bank',
        'RSCB' => 'Rajasthan State Co-operative Bank',
        'MSCI' => 'Maharashtra State Co-operative Bank',
        'ADCB' => 'Ahmedabad District Co-operative Bank',
        'SJSB' => 'Solapur Janata Sahakari Bank',
        'TJSB' => 'TJSB Sahakari Bank',
        'JANA' => 'Jana Small Finance Bank',
        'SURY' => 'Suryoday Small Finance Bank',
        'UTKS' => 'Utkarsh Small Finance Bank',
        'FINO' => 'Fino Payments Bank',
    ];

    public static function fromIfsc(?string $ifsc): ?string
    {
        $code = strtoupper(substr(preg_replace('/\s+/', '', (string) $ifsc) ?? '', 0, 4));

        return self::BANKS[$code] ?? null;
    }

    /** The saved name, or the name the IFSC gives when the saved name is blank. */
    public static function orFromIfsc(?string $name, ?string $ifsc): string
    {
        $name = trim((string) $name);

        return $name !== '' ? $name : (self::fromIfsc($ifsc) ?? '');
    }
}
