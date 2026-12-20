<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Presentation extends Model
{
    protected $table = 'presentations';

    protected $primaryKey = 'present_id';

    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'reveal_order',
        'reveal_mode',
        'reveal_type',
        'trans_duration_participants',
        'trans_duration_giftees',
        'bkgsong_file_url',
        'sfx_participants_file_url',
        'sfx_giftees_file_url',
    ];

    protected function casts(): array
    {
        return [
            'present_id' => 'integer',
            'event_id' => 'integer',
            'reveal_order' => 'integer',
            'reveal_mode' => 'integer',
            'reveal_type' => 'integer',
            'trans_duration_participants' => 'integer',
            'trans_duration_giftees' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id', 'event_id');
    }

    public static function normalizeAudioUrl(?string $url): ?string
    {
        $trimmed = trim((string) ($url ?? ''));
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#^/storage/events/([A-Za-z0-9._-]+\.(?:mp3|ogg|wav|m4a))$#i', $trimmed, $matches)) {
            return '/api/events/files/'.$matches[1];
        }

        return $trimmed;
    }

    /**
     * @return array{
     *     present_id: int,
     *     event_id: int,
     *     reveal_order: int,
     *     reveal_mode: int,
     *     reveal_type: int,
     *     trans_duration_participants: int,
     *     trans_duration_giftees: int,
     *     bkgsong_file_url: ?string,
     *     sfx_participants_file_url: ?string,
     *     sfx_giftees_file_url: ?string
     * }
     */
    public function toApiArray(): array
    {
        return [
            'present_id' => (int) $this->present_id,
            'event_id' => (int) $this->event_id,
            'reveal_order' => (int) $this->reveal_order,
            'reveal_mode' => (int) $this->reveal_mode,
            'reveal_type' => (int) $this->reveal_type,
            'trans_duration_participants' => (int) $this->trans_duration_participants,
            'trans_duration_giftees' => (int) $this->trans_duration_giftees,
            'bkgsong_file_url' => self::normalizeAudioUrl($this->bkgsong_file_url),
            'sfx_participants_file_url' => self::normalizeAudioUrl($this->sfx_participants_file_url),
            'sfx_giftees_file_url' => self::normalizeAudioUrl($this->sfx_giftees_file_url),
        ];
    }
}
