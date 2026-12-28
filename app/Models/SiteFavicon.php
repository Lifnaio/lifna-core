<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The icon a live site shows in browser tabs, kept so the sites list never waits on a customer's site.
 *
 * @property string $page_url
 * @property string|null $mime
 * @property string|null $data Base64; null when the site has no icon Lifna can show.
 * @property \Illuminate\Support\Carbon $checked_at
 */
class SiteFavicon extends Model
{
    protected $fillable = ['site_id', 'page_url', 'mime', 'data', 'checked_at'];

    #[\Override]
    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * A data URI rather than a Lifna address: an SVG from a customer's site opened on Lifna's own
     * domain could run its scripts there, but inside an <img> it can't.
     */
    public function dataUri(): ?string
    {
        return $this->mime !== null && $this->data !== null ? "data:{$this->mime};base64,{$this->data}" : null;
    }
}
