<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Orboni\Bagisto\Settings;

/*
 * The secrets version 1.0.0 saved as they were, encrypted as later versions
 * save them. Until it runs they are still read.
 */
return new class extends Migration
{
    private const FIELDS = [
        'sales.payment_methods.orboni.secret_key' => Settings::SECRET_KEY,
        'sales.payment_methods.orboni.webhook_secret' => Settings::WEBHOOK_SECRET,
    ];

    public function up(): void
    {
        $this->each(static fn (string $value, bool $plain): string => $plain ? Crypt::encryptString(trim($value)) : $value);
    }

    /** Version 1.0.0 reads only plain ones. */
    public function down(): void
    {
        $this->each(static function (string $value, bool $plain): string {
            try {
                return $plain ? $value : Crypt::decryptString($value);
            } catch (DecryptException) {
                return $value;
            }
        });
    }

    /**
     * @param  callable(string, bool): string  $change  the saved value and whether it is plain, to what it becomes
     */
    private function each(callable $change): void
    {
        foreach (self::FIELDS as $code => $pattern) {
            foreach (DB::table('core_config')->where('code', $code)->get(['id', 'value']) as $row) {
                $value = (string) $row->value;
                $new = $change($value, preg_match($pattern, trim($value)) === 1);
                if ($new !== $value) {
                    DB::table('core_config')->where('id', $row->id)->update(['value' => $new]);
                }
            }
        }
    }
};
