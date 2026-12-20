<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Participant extends Model
{
    protected $table = 'participants';

    protected $primaryKey = 'part_id';

    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'nickname',
        'password',
        'giftee',
        'wishlist',
    ];

    protected $hidden = [
        'password',
        'giftee',
    ];

    protected function nickname(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => trim($value),
        );
    }

    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id', 'event_id');
    }

    public function gifteeParticipant(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'giftee', 'part_id');
    }
}
