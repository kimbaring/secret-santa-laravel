<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Participant;
use App\Models\Presentation;
use App\Support\EventStorage;
use App\Support\ScopedToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PresentationAdminController extends Controller
{
    public function index(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        return response()->json([
            'presentations' => $this->listPresentations($event),
        ]);
    }

    public function show(Request $request, string $event_id, string $present_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $presentation = $this->findPresentation($event, $present_id);
        if (! $presentation) {
            return response()->json(['message' => 'Presentation not found.'], 404);
        }

        $participants = Participant::with('gifteeParticipant')
            ->where('event_id', $event->event_id)
            ->orderBy('part_id')
            ->get()
            ->map(fn (Participant $p) => [
                'part_id' => (int) $p->part_id,
                'nickname' => $p->nickname,
                'photo_file_url' => Participant::normalizePhotoUrl($p->photo_file_url),
                'giftee' => $p->giftee !== null ? (int) $p->giftee : null,
                'giftee_nickname' => $p->gifteeParticipant?->nickname,
            ])
            ->values();

        return response()->json([
            'presentation' => $presentation->toApiArray(),
            'event' => [
                'event_id' => (int) $event->event_id,
                'label' => $event->label,
                'description' => $event->description,
                'icon_file_url' => Event::normalizeBrandingUrl($event->icon_file_url),
                'bkg_file_url' => Event::normalizeBrandingUrl($event->bkg_file_url),
                'locked' => (int) $event->locked,
                'closed' => (int) $event->closed,
                'show_giftee_nickname' => (int) $event->show_giftee_nickname,
            ],
            'participants' => $participants,
        ]);
    }

    public function store(Request $request, string $event_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $validated = $this->validatePresentationRequest($request, $event, false);

        $initialAudioUrl = null;
        if (! $request->hasFile('bkgsong_file') && isset($validated['bkgsong_file_url'])) {
            $trimmed = trim((string) $validated['bkgsong_file_url']);
            $initialAudioUrl = $trimmed !== '' ? Presentation::normalizeAudioUrl($trimmed) : null;
        }

        $presentation = Presentation::create([
            'event_id' => $event->event_id,
            'reveal_order' => (int) $validated['reveal_order'],
            'reveal_mode' => (int) $validated['reveal_mode'],
            'reveal_type' => (int) ($validated['reveal_type'] ?? 0),
            'trans_duration_participants' => (int) $validated['trans_duration_participants'],
            'trans_duration_giftees' => (int) $validated['trans_duration_giftees'],
            'bkgsong_file_url' => $initialAudioUrl,
        ]);

        if ($request->hasFile('bkgsong_file')) {
            $audioFile = $request->file('bkgsong_file');
            $presentation->bkgsong_file_url = $this->storeAudioFile($event, $presentation, $audioFile);
            $presentation->save();
        }

        return response()->json([
            'message' => 'Presentation created.',
            'presentation' => $presentation->toApiArray(),
            'presentations' => $this->listPresentations($event),
        ], 201);
    }

    public function update(Request $request, string $event_id, string $present_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $presentation = $this->findPresentation($event, $present_id);
        if (! $presentation) {
            return response()->json(['message' => 'Presentation not found.'], 404);
        }

        $validated = $this->validatePresentationRequest($request, $event, true);

        $presentation->reveal_order = (int) $validated['reveal_order'];
        $presentation->reveal_mode = (int) $validated['reveal_mode'];
        if (array_key_exists('reveal_type', $validated)) {
            $presentation->reveal_type = (int) $validated['reveal_type'];
        }
        $presentation->trans_duration_participants = (int) $validated['trans_duration_participants'];
        $presentation->trans_duration_giftees = (int) $validated['trans_duration_giftees'];

        $oldAudioUrl = $presentation->bkgsong_file_url;

        if ($request->hasFile('bkgsong_file')) {
            EventStorage::deleteLocalEventFile($oldAudioUrl, EventStorage::AUDIO_EXTENSIONS);
            $presentation->bkgsong_file_url = $this->storeAudioFile($event, $presentation, $request->file('bkgsong_file'));
        } elseif ($request->boolean('remove_bkgsong')) {
            EventStorage::deleteLocalEventFile($oldAudioUrl, EventStorage::AUDIO_EXTENSIONS);
            $presentation->bkgsong_file_url = null;
        } elseif ($request->exists('bkgsong_file_url')) {
            $trimmed = trim((string) ($validated['bkgsong_file_url'] ?? ''));
            $normalized = $trimmed !== '' ? Presentation::normalizeAudioUrl($trimmed) : null;
            if ($normalized !== Presentation::normalizeAudioUrl($oldAudioUrl)) {
                EventStorage::deleteLocalEventFile($oldAudioUrl, EventStorage::AUDIO_EXTENSIONS);
            }
            $presentation->bkgsong_file_url = $normalized;
        }

        $presentation->save();

        return response()->json([
            'message' => 'Presentation updated.',
            'presentation' => $presentation->toApiArray(),
            'presentations' => $this->listPresentations($event),
        ]);
    }

    public function destroy(Request $request, string $event_id, string $present_id): JsonResponse
    {
        $event = $this->findEvent($event_id);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        if ($authError = $this->authorizeAdmin($request, $event)) {
            return $authError;
        }

        $presentation = $this->findPresentation($event, $present_id);
        if (! $presentation) {
            return response()->json(['message' => 'Presentation not found.'], 404);
        }

        EventStorage::deleteLocalEventFile($presentation->bkgsong_file_url, EventStorage::AUDIO_EXTENSIONS);
        $presentation->delete();

        return response()->json([
            'message' => 'Presentation deleted.',
            'presentations' => $this->listPresentations($event),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePresentationRequest(Request $request, Event $event, bool $isUpdate): array
    {
        $rules = [
            'event_id' => [
                'sometimes',
                'integer',
                'exists:events,event_id',
                function (string $attribute, mixed $value, Closure $fail) use ($event): void {
                    if ((int) $value !== (int) $event->event_id) {
                        $fail('Presentations can only be managed for the authenticated event.');
                    }
                },
            ],
            'reveal_order' => ['required', 'integer', 'in:0,1,2'],
            'reveal_mode' => ['required', 'integer', 'in:0,1,2,3,4'],
            'reveal_type' => ['sometimes', 'integer', 'in:0,1,2'],
            'trans_duration_participants' => ['required', 'integer', 'min:0', 'max:60000'],
            'trans_duration_giftees' => ['required', 'integer', 'min:0', 'max:60000'],
            'bkgsong_file' => ['nullable', 'file', 'mimes:mp3,ogg,wav,m4a,mpeg,mpga', 'max:20480'],
            'bkgsong_file_url' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                    if ($request->hasFile('bkgsong_file')) {
                        return;
                    }
                    $trimmed = trim((string) ($value ?? ''));
                    if ($trimmed === '') {
                        return;
                    }
                    $isHttpUrl = preg_match('#^https?://#i', $trimmed) === 1
                        && filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
                    $isLocalEventAudio = EventStorage::extractLocalEventFilePath($trimmed, EventStorage::AUDIO_EXTENSIONS) !== null;
                    if (! $isHttpUrl && ! $isLocalEventAudio) {
                        $fail('The background song URL must be a valid http(s) URL or uploaded audio file path.');
                    }
                },
            ],
        ];

        if ($isUpdate) {
            $rules['remove_bkgsong'] = ['sometimes', 'boolean'];
        }

        return $request->validate($rules);
    }

    private function storeAudioFile(Event $event, Presentation $presentation, UploadedFile $file): string
    {
        $origExt = strtolower((string) $file->getClientOriginalExtension());
        $guessedExt = strtolower((string) $file->extension());

        $ext = $this->resolveAudioExtension($origExt, $guessedExt);
        $filename = "bkgsong_{$event->event_id}_{$presentation->present_id}_".time().'_'.bin2hex(random_bytes(3)).".{$ext}";

        Storage::disk('public')->putFileAs('events', $file, $filename);

        return "/api/events/files/{$filename}";
    }

    private function resolveAudioExtension(string $origExt, string $guessedExt): string
    {
        $normalize = static fn (string $ext): string => match ($ext) {
            'mpeg', 'mpga' => 'mp3',
            default => $ext,
        };

        $normGuessed = $normalize($guessedExt);
        if (in_array($normGuessed, EventStorage::AUDIO_EXTENSIONS, true)) {
            return $normGuessed;
        }

        $normOrig = $normalize($origExt);
        if (in_array($normOrig, EventStorage::AUDIO_EXTENSIONS, true)) {
            return $normOrig;
        }

        return 'mp3';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listPresentations(Event $event): array
    {
        return Presentation::where('event_id', $event->event_id)
            ->orderBy('present_id')
            ->get()
            ->map(fn (Presentation $presentation) => $presentation->toApiArray())
            ->values()
            ->all();
    }

    private function findEvent(string $eventId): ?Event
    {
        if (! ctype_digit($eventId)) {
            return null;
        }

        return Event::find((int) $eventId);
    }

    private function findPresentation(Event $event, string $presentId): ?Presentation
    {
        if (! ctype_digit($presentId)) {
            return null;
        }

        return Presentation::where('event_id', $event->event_id)
            ->where('present_id', (int) $presentId)
            ->first();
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
}
