<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Company name and logo shown in the header, the browser tab, the sign-in card, and the installed app.
 * Set on Settings. Falls back to the app name and the HRMS mark.
 */
class Brand
{
    public static function company(): ?Company
    {
        if (app()->bound('hrms.brand.company')) {
            return app('hrms.brand.company');
        }

        try {
            $company = Schema::hasTable('companies')
                ? Company::query()->where('is_active', true)->orderBy('id')->first()
                : null;
        } catch (Throwable) {
            $company = null;
        }
        app()->instance('hrms.brand.company', $company);

        return $company;
    }

    public static function forget(): void
    {
        app()->forgetInstance('hrms.brand.company');
    }

    public static function name(): string
    {
        foreach ([trim((string) self::company()?->name), trim((string) config('app.name', ''))] as $name) {
            if ($name !== '' && strcasecmp($name, 'Laravel') !== 0) {
                return $name;
            }
        }

        return 'HRMS';
    }

    public static function hasLogo(): bool
    {
        $path = (string) self::company()?->logo_path;

        try {
            return $path !== '' && Storage::disk('local')->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /** Header and sign-in logo. The HRMS mark stays on app icons. */
    public static function logoUrl(): string
    {
        return self::hasLogo()
            ? route('brand.logo', ['v' => self::version()])
            : asset('icons/icon-192.png');
    }

    public static function iconUrl(int $size = 192): string
    {
        return self::hasLogo()
            ? route('brand.logo', ['v' => self::version()])
            : asset('icons/icon-'.$size.'.png');
    }

    public static function version(): string
    {
        $company = self::company();

        return substr(md5($company?->logo_path.'|'.$company?->updated_at), 0, 8);
    }
}
