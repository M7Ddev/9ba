<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The one recovery code of a client.
 *
 * @property string $client_id
 * @property string $code_hash
 */
class RecoveryCode extends Model
{
    /** No 0/O, 1/I/L or U: codes are copied by hand from one phone to another. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const PREFIX = 'SABA';

    protected $fillable = ['client_id', 'code_hash'];

    protected $hidden = ['code_hash'];

    /** A new code, e.g. "SABA-7K2M-X9QP-4TRW" (about 59 bits, so not guessable). */
    public static function generate(): string
    {
        $groups = [self::PREFIX];

        for ($group = 0; $group < 3; $group++) {
            $text = '';
            for ($i = 0; $i < 4; $i++) {
                $text .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $text;
        }

        return implode('-', $groups);
    }

    /**
     * The hash to look a typed code up by. Case, spaces, dashes, a missing
     * prefix and Arabic digits are all forgiven.
     *
     * A fast hash is enough: unlike a password, the code is random and long.
     */
    public static function hash(string $typed): string
    {
        $western = strtr($typed, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));
        $code = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($western));

        if (strlen($code) === 16 && str_starts_with($code, self::PREFIX)) {
            $code = substr($code, strlen(self::PREFIX));
        }

        return hash('sha256', $code);
    }
}
