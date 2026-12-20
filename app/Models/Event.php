<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $table = 'events';

    protected $primaryKey = 'event_id';

    public $timestamps = false;

    protected $fillable = [
        'label',
        'password',
        'icon_file_url',
        'bkg_file_url',
        'locked',
        'closed',
        'show_giftee_nickname',
        'description',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'locked' => 'integer',
            'closed' => 'integer',
            'show_giftee_nickname' => 'integer',
        ];
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class, 'event_id', 'event_id');
    }
}
