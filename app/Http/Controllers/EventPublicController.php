<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Participant;
use App\Support\ScopedToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class EventPublicController extends Controller
{
    public function show(string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $participants = Participant::where('event_id', $event->event_id)
            ->orderBy('part_id')
            ->get()
            ->map(fn (Participant $p) => [
                'part_id' => (int) $p->part_id,
                'nickname' => $p->nickname,
                'has_password' => $p->hasPassword(),
            ])
            ->values();

        return response()->json([
            'event' => [
                'event_id' => (int) $event->event_id,
                'label' => $event->label,
                'description' => $event->description,
                'icon_file_url' => Event::normalizeBrandingUrl($event->icon_file_url),
                'bkg_file_url' => Event::normalizeBrandingUrl($event->bkg_file_url),
                'locked' => (int) $event->locked,
                'closed' => (int) $event->closed,
                'show_giftee_info' => (int) $event->show_giftee_info,
                'show_giftee_nickname' => (int) $event->show_giftee_nickname,
            ],
            'participants' => $participants,
        ]);
    }

    public function join(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ((int) $event->closed === 1) {
            return response()->json([
                'message' => 'This event is closed and no longer accepting participants.',
            ], 403);
        }

        $trimmedNickname = trim((string) $request->input('nickname', ''));
        $request->merge(['nickname' => $trimmedNickname]);

        $validated = $request->validate([
            'nickname' => ['required', 'string', 'min:1', 'max:255'],
            'wishlist' => ['nullable', 'string', 'max:10000'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        $duplicateExists = Participant::where('event_id', $event->event_id)
            ->whereRaw('LOWER(TRIM(nickname)) = ?', [mb_strtolower($validated['nickname'])])
            ->exists();

        if ($duplicateExists) {
            return $this->duplicateNicknameResponse();
        }

        $rawPassword = $request->input('password');
        $hashedPassword = ($rawPassword !== null && $rawPassword !== '')
            ? Hash::make((string) $rawPassword)
            : null;

        try {
            $participant = Participant::create([
                'event_id' => $event->event_id,
                'nickname' => $validated['nickname'],
                'wishlist' => $validated['wishlist'] ?? null,
                'password' => $hashedPassword,
                'giftee' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->duplicateNicknameResponse();
        }

        return response()->json([
            'message' => 'Successfully joined the event.',
            'participant' => [
                'part_id' => (int) $participant->part_id,
                'nickname' => $participant->nickname,
                'has_password' => $participant->hasPassword(),
            ],
        ], 201);
    }

    public function access(Request $request, string $event_id, string $part_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $participant = $this->findParticipant($event, $part_id);
        if (! $participant) {
            return response()->json(['message' => 'Participant not found.'], 404);
        }

        if ($participant->hasPassword()) {
            $inputPassword = (string) $request->input('password', '');
            $valid = false;
            if ($inputPassword !== '') {
                try {
                    $valid = Hash::check($inputPassword, $participant->password);
                } catch (\RuntimeException) {
                    $valid = false;
                }
            }
            if (! $valid) {
                return response()->json(['message' => 'Invalid password.'], 401);
            }
        }

        $token = ScopedToken::issueParticipantToken($participant);

        $gifteePayload = null;
        if ((int) $event->show_giftee_info === 1 && $participant->giftee !== null) {
            $giftee = Participant::where('event_id', $event->event_id)
                ->where('part_id', $participant->giftee)
                ->first();

            if ($giftee) {
                $gifteePayload = [
                    'part_id' => (int) $giftee->part_id,
                    'wishlist' => $giftee->wishlist,
                ];
                if ((int) $event->show_giftee_nickname === 1) {
                    $gifteePayload['nickname'] = $giftee->nickname;
                }
            }
        }

        return response()->json([
            'access_token' => $token,
            'event_closed' => (int) $event->closed,
            'show_giftee_info' => (int) $event->show_giftee_info,
            'show_giftee_nickname' => (int) $event->show_giftee_nickname,
            'participant' => [
                'part_id' => (int) $participant->part_id,
                'nickname' => $participant->nickname,
                'wishlist' => $participant->wishlist,
                'has_password' => $participant->hasPassword(),
            ],
            'giftee' => $gifteePayload,
        ]);
    }

    public function updateWishlist(Request $request, string $event_id, string $part_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $participant = $this->findParticipant($event, $part_id);
        if (! $participant) {
            return response()->json(['message' => 'Participant not found.'], 404);
        }

        if ($authError = $this->authorizeParticipant($request, $event, $participant, "You are not authorized to update this participant's wishlist.")) {
            return $authError;
        }

        if ((int) $event->closed === 1) {
            return response()->json([
                'message' => 'This event is closed. Wishlists can no longer be edited.',
            ], 403);
        }

        $validated = $request->validate([
            'wishlist' => ['nullable', 'string', 'max:10000'],
        ]);

        $participant->wishlist = $validated['wishlist'] ?? null;
        $participant->save();

        return response()->json([
            'message' => 'Wishlist updated.',
            'participant' => [
                'part_id' => (int) $participant->part_id,
                'nickname' => $participant->nickname,
                'wishlist' => $participant->wishlist,
                'has_password' => $participant->hasPassword(),
            ],
        ]);
    }

    public function setPassword(Request $request, string $event_id, string $part_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $participant = $this->findParticipant($event, $part_id);
        if (! $participant) {
            return response()->json(['message' => 'Participant not found.'], 404);
        }

        if ($authError = $this->authorizeParticipant($request, $event, $participant, "You are not authorized to set this participant's password.")) {
            return $authError;
        }

        if ($participant->hasPassword()) {
            return response()->json([
                'message' => 'A password has already been set for this participant.',
            ], 409);
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:1', 'max:255'],
        ]);

        $participant->password = Hash::make($validated['password']);
        $participant->save();

        return response()->json([
            'message' => 'Password added successfully.',
            'access_token' => ScopedToken::issueParticipantToken($participant),
            'participant' => [
                'part_id' => (int) $participant->part_id,
                'nickname' => $participant->nickname,
                'wishlist' => $participant->wishlist,
                'has_password' => $participant->hasPassword(),
            ],
        ]);
    }

    private function authorizeParticipant(
        Request $request,
        Event $event,
        Participant $participant,
        string $forbiddenMessage,
    ): ?JsonResponse {
        $claims = ScopedToken::parseBearer($request->bearerToken());
        if ($claims === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        if (
            ($claims['type'] ?? '') !== 'participant'
            || (int) ($claims['event_id'] ?? 0) !== (int) $event->event_id
            || (int) ($claims['part_id'] ?? 0) !== (int) $participant->part_id
        ) {
            return response()->json([
                'message' => $forbiddenMessage,
            ], 403);
        }

        $expectedFp = hash('sha256', (string) ($participant->password ?? ''));
        if (! hash_equals($expectedFp, (string) ($claims['pwd_fp'] ?? ''))) {
            return response()->json(['message' => 'Participant session invalidated.'], 401);
        }

        return null;
    }

    public function serveFile(string $filePath): Response
    {
        if (str_contains($filePath, '..') || str_contains($filePath, '\\') || str_contains($filePath, "\0")) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $normalized = ltrim($filePath, '/');
        if (str_starts_with($normalized, 'events/')) {
            $normalized = substr($normalized, strlen('events/'));
        }

        if (! preg_match('/^[A-Za-z0-9._-]+\.(jpg|jpeg|png|webp|avif|mp3|ogg|wav|m4a)$/i', $normalized, $matches)) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $relativePath = "events/{$normalized}";
        if (! Storage::disk('public')->exists($relativePath)) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $ext = strtolower($matches[1]);
        $isAudio = in_array($ext, ['mp3', 'ogg', 'wav', 'm4a'], true);
        $fallbackMime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'mp3' => 'audio/mpeg',
            'ogg' => 'audio/ogg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
        };
        $contentType = Storage::disk('public')->mimeType($relativePath) ?: $fallbackMime;

        if ($isAudio) {
            return response()->file(Storage::disk('public')->path($relativePath), [
                'Content-Type' => $contentType,
                'Cache-Control' => 'public, max-age=86400',
                'Accept-Ranges' => 'bytes',
            ]);
        }

        return Storage::disk('public')->response($relativePath, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    private function findEvent(string $eventId): ?Event
    {
        if (! ctype_digit($eventId)) {
            return null;
        }

        return Event::find((int) $eventId);
    }

    private function findParticipant(Event $event, string $partId): ?Participant
    {
        if (! ctype_digit($partId)) {
            return null;
        }

        return Participant::where('event_id', $event->event_id)
            ->where('part_id', (int) $partId)
            ->first();
    }

    private function duplicateNicknameResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'This nickname has already joined this event.',
            'errors' => [
                'nickname' => ['This nickname has already joined this event.'],
            ],
        ], 422);
    }
}
