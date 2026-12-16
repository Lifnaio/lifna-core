<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public key an operator added so they can SSH into new servers with their own key, alongside Lifna's.
 *
 * @property int $id
 * @property string $name
 * @property string $public_key
 * @property string $fingerprint_md5
 * @property int|null $added_by
 */
class OperatorSshKey extends Model
{
    protected $fillable = ['name', 'public_key', 'fingerprint_md5', 'added_by'];

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /** The MD5 fingerprint providers look keys up by, or null when the text isn't an OpenSSH public key. */
    public static function fingerprintOf(string $publicKey): ?string
    {
        if (preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com)\s+([A-Za-z0-9+\/]+={0,2})(\s+.*)?$/', trim($publicKey), $m) !== 1) {
            return null;
        }
        $blob = base64_decode($m[2], true);
        // The key blob starts with its own type, so a pasted type that doesn't match it is not a real key.
        if ($blob === false || strlen($blob) < 4 || substr($blob, 4, strlen($m[1])) !== $m[1]) {
            return null;
        }

        return implode(':', str_split(md5($blob), 2));
    }
}
