<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ChannelGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A name for a few channels together ("Learning", "Unwind"), so the feed can
 * be narrowed to one of them. A channel is in at most one group.
 *
 * @property int $id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name'])]
class ChannelGroup extends Model
{
    /** @use HasFactory<ChannelGroupFactory> */
    use HasFactory;

    /** @return HasMany<Channel, $this> */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }
}
