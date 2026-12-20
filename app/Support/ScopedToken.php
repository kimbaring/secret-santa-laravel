<?php

namespace App\Support;

use App\Models\Event;
use App\Models\Participant;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class ScopedToken
{
    public static function issueAdminToken(Event $event, int $ttlSeconds = 43200): string
    {
        $payload = [
            'type' => 'admin',
            'event_id' => (int) $event->event_id,
            'pwd_fp' => hash('sha256', (string) $event->password),
            'exp' => time() + $ttlSeconds,
        ];

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function issueParticipantToken(Participant $participant, int $ttlSeconds = 86400): string
    {
        $payload = [
            'type' => 'participant',
            'event_id' => (int) $participant->event_id,
            'part_id' => (int) $participant->part_id,
            'pwd_fp' => hash('sha256', (string) ($participant->password ?? '')),
            'exp' => time() + $ttlSeconds,
        ];

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function parseBearer(?string $bearerToken): ?array
    {
        if ($bearerToken === null || trim($bearerToken) === '') {
            return null;
        }

        try {
            $json = Crypt::decryptString($bearerToken);
            $claims = json_decode($json, true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($claims) || ! isset($claims['exp']) || ! is_int($claims['exp'])) {
            return null;
        }

        if ($claims['exp'] < time()) {
            return null;
        }

        return $claims;
    }
}
