<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

class AppSetting extends Model
{
    public $timestamps = false;

    /**
     * Keys whose values must always be encrypted at rest in the database.
     *
     * @var list<string>
     */
    private const ENCRYPTED_KEYS = [
        'paystack_secret_key',
        'paystack_public_key',
        'moolre_secret_key',
        'moolre_public_key',
        'moolre_api_key',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = ['key', 'value', 'updated_at'];

    public static function getValue(string $key, ?string $default = null): ?string
    {
        if (! self::tableExists()) {
            return $default;
        }

        $row = static::query()->where('key', $key)->first();
        $val = $row?->value;

        if ($val === null || $val === '') {
            return $default;
        }

        if (in_array($key, self::ENCRYPTED_KEYS, true)) {
            try {
                return Crypt::decryptString($val);
            } catch (\Throwable) {
                return $val;
            }
        }

        return $val;
    }

    public static function setValue(string $key, ?string $value): void
    {
        if (! self::tableExists()) {
            return;
        }

        if ($value !== null && $value !== '' && in_array($key, self::ENCRYPTED_KEYS, true)) {
            $value = Crypt::encryptString($value);
        }

        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_at' => now()],
        );
    }

    /**
     * Resolve Paystack secret key from .env/config first, then encrypted DB setting.
     */
    public static function getPaystackSecretKey(): ?string
    {
        $envKey = config('services.paystack.secret_key');
        if (filled($envKey)) {
            return (string) $envKey;
        }

        return self::getValue('paystack_secret_key');
    }

    /**
     * Resolve Paystack public key from .env/config first, then encrypted DB setting.
     */
    public static function getPaystackPublicKey(): ?string
    {
        $envKey = config('services.paystack.public_key');
        if (filled($envKey)) {
            return (string) $envKey;
        }

        return self::getValue('paystack_public_key');
    }

    private static function tableExists(): bool
    {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $exists = Schema::hasTable((new static)->getTable());

        return $exists;
    }
}
