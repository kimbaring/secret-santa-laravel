<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Participant;
use App\Models\Presentation;
use App\Support\EventStorage;
use App\Support\ScopedToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class EventAdminController extends Controller
{
    public function login(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        try {
            $valid = Hash::check($validated['password'], $event->password);
        } catch (\RuntimeException) {
            $valid = false;
        }

        if (! $valid) {
            return response()->json(['message' => 'Invalid admin password.'], 401);
        }

        return response()->json([
            'admin_token' => ScopedToken::issueAdminToken($event),
        ]);
    }

    public function dashboard(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        return response()->json($this->formatDashboardPayload($event));
    }

    public function generate(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        if ((int) $event->locked === 1 || (int) $event->closed === 1) {
            return response()->json([
                'message' => 'Giftee generation is blocked when the event is locked or closed.',
            ], 403);
        }

        $ids = Participant::where('event_id', $event->event_id)
            ->orderBy('part_id')
            ->pluck('part_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $n = count($ids);
        if ($n < 2) {
            return response()->json([
                'message' => 'At least 2 participants are required to generate giftee assignments.',
                'errors' => [
                    'participants' => ['At least 2 participants are required to generate giftee assignments.'],
                ],
            ], 422);
        }

        // Fisher-Yates shuffle + single-cycle shift guarantees a valid derangement
        for ($i = $n - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }

        DB::transaction(function () use ($event, $ids, $n): void {
            for ($i = 0; $i < $n; $i++) {
                Participant::where('event_id', $event->event_id)
                    ->where('part_id', $ids[$i])
                    ->update(['giftee' => $ids[($i + 1) % $n]]);
            }
        });

        return response()->json(array_merge(
            ['message' => 'Giftee assignments generated.'],
            $this->formatDashboardPayload($event->fresh()),
        ));
    }

    public function toggleLock(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        if ((int) $event->closed === 1) {
            return response()->json([
                'message' => 'Cannot change lock status after the event is closed.',
            ], 403);
        }

        if ($request->exists('locked')) {
            $request->validate([
                'locked' => ['required', 'boolean'],
            ]);
            $event->locked = $request->boolean('locked') ? 1 : 0;
        } else {
            $event->locked = ((int) $event->locked === 1) ? 0 : 1;
        }

        $event->save();

        return response()->json($this->formatDashboardPayload($event));
    }

    public function toggleShowGifteeInfo(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        if ($request->exists('show_giftee_info')) {
            $request->validate([
                'show_giftee_info' => ['required', 'boolean'],
            ]);
            $event->show_giftee_info = $request->boolean('show_giftee_info') ? 1 : 0;
        } else {
            $event->show_giftee_info = ((int) $event->show_giftee_info === 1) ? 0 : 1;
        }

        $event->save();

        return response()->json($this->formatDashboardPayload($event));
    }

    public function toggleShowGifteeNickname(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        if ($request->exists('show_giftee_nickname')) {
            $request->validate([
                'show_giftee_nickname' => ['required', 'boolean'],
            ]);
            $event->show_giftee_nickname = $request->boolean('show_giftee_nickname') ? 1 : 0;
        } else {
            $event->show_giftee_nickname = ((int) $event->show_giftee_nickname === 1) ? 0 : 1;
        }

        $event->save();

        return response()->json($this->formatDashboardPayload($event));
    }

    public function closeEvent(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        if ($request->exists('closed')) {
            $request->validate([
                'closed' => ['boolean'],
            ]);
            if (! $request->boolean('closed')) {
                return response()->json([
                    'message' => 'Closing an event is permanent; closed cannot be set to 0.',
                ], 403);
            }
        }

        if ((int) $event->closed === 1) {
            return response()->json([
                'message' => 'This event is already permanently closed.',
            ], 403);
        }

        $total = Participant::where('event_id', $event->event_id)->count();
        $unassigned = Participant::where('event_id', $event->event_id)
            ->whereNull('giftee')
            ->count();

        if ($total < 2 || $unassigned > 0) {
            return response()->json([
                'message' => 'All participants must have a generated giftee before closing the event.',
                'errors' => [
                    'closed' => ['All participants must have a generated giftee before closing the event.'],
                ],
            ], 422);
        }

        $event->closed = 1;
        $event->save();

        return response()->json($this->formatDashboardPayload($event));
    }

    public function uploadBranding(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:icon,bkg'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $type = $validated['type'];
        $column = $type === 'icon' ? 'icon_file_url' : 'bkg_file_url';
        $file = $request->file('file');

        $origExt = strtolower((string) $file->getClientOriginalExtension());
        $guessedExt = strtolower((string) $file->extension());
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($guessedExt, ['jpg', 'jpeg'], true) && in_array($origExt, ['jpg', 'jpeg'], true)) {
            $ext = $origExt;
        } elseif (in_array($guessedExt, $allowedExts, true)) {
            $ext = $guessedExt;
        } else {
            $ext = in_array($origExt, $allowedExts, true) ? $origExt : 'png';
        }

        // Delete existing file referenced by the DB column (even if extension changed)
        EventStorage::deleteLocalEventFile($event->{$column}, EventStorage::IMAGE_EXTENSIONS);

        $filename = "{$type}_{$event->event_id}.{$ext}";
        Storage::disk('public')->putFileAs('events', $file, $filename);

        $publicUrl = "/api/events/files/{$filename}";
        $event->{$column} = $publicUrl;
        $event->save();

        return response()->json(array_merge(
            [
                'message' => 'Branding image uploaded.',
                'type' => $type,
                'url' => $publicUrl,
            ],
            $this->formatDashboardPayload($event),
        ));
    }

    public function uploadParticipantPhoto(Request $request, string $event_id, string $part_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $participant = $this->findParticipant($event, $part_id);
        if (! $participant) {
            return response()->json(['message' => 'Participant not found.'], 404);
        }

        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120'],
        ]);

        $file = $request->file('photo');
        $origExt = strtolower((string) $file->getClientOriginalExtension());
        $guessedExt = strtolower((string) $file->extension());
        $allowedExts = EventStorage::IMAGE_EXTENSIONS;

        if (in_array($guessedExt, ['jpg', 'jpeg'], true) && in_array($origExt, ['jpg', 'jpeg'], true)) {
            $ext = $origExt;
        } elseif (in_array($guessedExt, $allowedExts, true)) {
            $ext = $guessedExt;
        } else {
            $ext = in_array($origExt, $allowedExts, true) ? $origExt : 'png';
        }

        EventStorage::deleteLocalEventFile($participant->photo_file_url, EventStorage::IMAGE_EXTENSIONS);

        $filename = "part_{$event->event_id}_{$participant->part_id}_".time().'_'.bin2hex(random_bytes(3)).".{$ext}";
        Storage::disk('public')->putFileAs('events', $file, $filename);

        $publicUrl = "/api/events/files/{$filename}";
        $participant->photo_file_url = $publicUrl;
        $participant->save();

        return response()->json(array_merge(
            [
                'message' => 'Participant photo uploaded.',
                'photo_file_url' => $publicUrl,
            ],
            $this->formatDashboardPayload($event),
        ));
    }

    public function deleteParticipantPhoto(Request $request, string $event_id, string $part_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $participant = $this->findParticipant($event, $part_id);
        if (! $participant) {
            return response()->json(['message' => 'Participant not found.'], 404);
        }

        EventStorage::deleteLocalEventFile($participant->photo_file_url, EventStorage::IMAGE_EXTENSIONS);

        $participant->photo_file_url = null;
        $participant->save();

        return response()->json(array_merge(
            [
                'message' => 'Participant photo removed.',
                'photo_file_url' => null,
            ],
            $this->formatDashboardPayload($event),
        ));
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

    private function findEvent(string $eventId): ?Event
    {
        if (! ctype_digit($eventId)) {
            return null;
        }

        return Event::find((int) $eventId);
    }

    private function authorizeAdmin(Request $request, Event $event): ?JsonResponse
    {
        $claims = ScopedToken::parseBearer($request->bearerToken());
        if ($claims === null) {
            return response()->json(['message' => 'Admin authentication required.'], 401);
        }

        if (
            ($claims['type'] ?? '') !== 'admin'
            || (int) ($claims['event_id'] ?? 0) !== (int) $event->event_id
        ) {
            return response()->json(['message' => 'Not authorized for this event.'], 403);
        }

        $expectedFp = hash('sha256', (string) $event->password);
        if (! hash_equals($expectedFp, (string) ($claims['pwd_fp'] ?? ''))) {
            return response()->json(['message' => 'Admin session invalidated.'], 401);
        }

        return null;
    }

    private function formatDashboardPayload(Event $event): array
    {
        $participants = Participant::with('gifteeParticipant')
            ->where('event_id', $event->event_id)
            ->orderBy('part_id')
            ->get()
            ->map(fn (Participant $p) => [
                'part_id' => (int) $p->part_id,
                'nickname' => $p->nickname,
                'wishlist' => $p->wishlist,
                'photo_file_url' => Participant::normalizePhotoUrl($p->photo_file_url),
                'has_password' => $p->hasPassword(),
                'giftee' => $p->giftee !== null ? (int) $p->giftee : null,
                'giftee_nickname' => $p->gifteeParticipant?->nickname,
            ])
            ->values();

        $presentations = Presentation::where('event_id', $event->event_id)
            ->orderBy('present_id')
            ->get()
            ->map(fn (Presentation $presentation) => $presentation->toApiArray())
            ->values();

        return [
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
            'presentations' => $presentations,
        ];
    }
}
