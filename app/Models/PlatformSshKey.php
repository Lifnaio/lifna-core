<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * The SSH key Lifna puts on every server it creates, so operators can always get in.
 *
 * @property int $id
 * @property string $name
 * @property string $public_key
 * @property string $private_key
 * @property string $fingerprint_md5
 * @property string $fingerprint_sha256
 */
class PlatformSshKey extends Model
{
    protected $fillable = ['name', 'public_key', 'private_key', 'fingerprint_md5', 'fingerprint_sha256'];

    protected $hidden = ['private_key'];

    public function getPrivateKeyDecrypted(): string
    {
        return Crypt::decryptString($this->private_key);
    }
}
