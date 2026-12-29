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

    /**
     * Name to store. An unknown IFSC still keeps the account and is stored under its IFSC bank code.
     */
    public static function toStore(?string $name, ?string $ifsc): string
    {
        $known = self::orFromIfsc($name, $ifsc);
        if ($known !== '') {
            return $known;
        }

        $code = strtoupper(substr(preg_replace('/\s+/', '', (string) $ifsc) ?? '', 0, 4));

        return $code !== '' ? $code.' Bank' : '';
    }

    /** Kotak transfers inside Kotak, so a Kotak account may be saved without an IFSC. */
    public static function isKotak(?string $name): bool
    {
        $compact = strtoupper(preg_replace('/[^A-Za-z]+/', '', (string) $name) ?? '');

        return str_starts_with($compact, 'KOTAK') || in_array($compact, ['KKBK', 'KKBKBANK'], true);
    }

    /** IFSC is optional only for a Kotak bank name. */
    public static function ifscOptional(?string $name): bool
    {
        return self::isKotak($name);
    }

    /** Whether a saved payout account is complete enough to pay into. */
    public static function accountReady(mixed $bank): bool
    {
        if (! $bank || blank($bank->account_number)) {
            return false;
        }

        return filled($bank->ifsc) || self::ifscOptional($bank->bank_name);
    }

    /** A filled IFSC decides the bank. Without one, only a Kotak bank name counts as Kotak. */
    public static function accountIsKotak(mixed $bank): bool
    {
        if (! $bank) {
            return false;
        }
        $ifsc = strtoupper(trim((string) $bank->ifsc));

        return $ifsc !== '' ? str_starts_with($ifsc, 'KKBK') : self::isKotak($bank->bank_name);
    }

    /** The saved name, or the name the IFSC gives when the saved name is blank. */
    public static function orFromIfsc(?string $name, ?string $ifsc): string
    {
        $name = trim((string) $name);

        return $name !== '' ? $name : (self::fromIfsc($ifsc) ?? '');
    }
}
