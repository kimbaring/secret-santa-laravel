<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Participant;
use App\Models\Presentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PresentationAndPhotoApiTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(array $overrides = []): Event
    {
        return Event::create(array_merge([
            'label' => 'Christmas Reveal 2026',
            'password' => Hash::make('admin-secret'),
            'icon_file_url' => '',
            'bkg_file_url' => '',
            'locked' => 0,
            'closed' => 0,
            'description' => 'Annual holiday gift reveal',
        ], $overrides));
    }

    private function loginAdmin(Event $event, string $password = 'admin-secret'): string
    {
        return $this->postJson("/api/events/{$event->event_id}/admin/login", [
            'password' => $password,
        ])->assertOk()->json('admin_token');
    }

    private function fakePng(string $name = 'avatar.png'): UploadedFile
    {
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function fakeWebp(string $name = 'avatar.webp'): UploadedFile
    {
        $bytes = hex2bin('524946461a000000574542505650384c0d0000002f000000000710fd8ffe07000000');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function fakeAvif(string $name = 'avatar.avif'): UploadedFile
    {
        $bytes = pack('N', 28).'ftypavif'.pack('N', 0).'avifmif1miaf';

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function fakeWav(string $name = 'jingle.wav'): UploadedFile
    {
        // Minimal valid RIFF/WAVE header (44 bytes)
        $bytes = 'RIFF'.pack('V', 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', 0);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    public function test_admin_participant_photo_upload_replace_serve_and_delete(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $otherEvent = $this->createEvent(['label' => 'Other Event', 'password' => Hash::make('other-secret')]);
        $alice = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Alice']);
        $bob = Participant::create(['event_id' => $otherEvent->event_id, 'nickname' => 'Bob']);

        // Unauthenticated -> 401
        $this->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
            'photo' => $this->fakePng(),
        ])->assertUnauthorized();

        $token = $this->loginAdmin($event);

        // Cross-event participant -> 404 on event scope
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$bob->part_id}/photo", [
                'photo' => $this->fakePng(),
            ])->assertNotFound();

        // Wrong event token -> 403
        $this->withToken($token)
            ->post("/api/events/{$otherEvent->event_id}/admin/participants/{$bob->part_id}/photo", [
                'photo' => $this->fakePng(),
            ])->assertForbidden();

        // Invalid MIME -> 422
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => UploadedFile::fake()->createWithContent('bad.txt', 'not-an-image'),
            ])->assertUnprocessable()->assertJsonValidationErrors(['photo']);

        // Oversized (> 5MB) -> 422
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => UploadedFile::fake()->create('huge.png', 6000, 'image/png'),
            ])->assertUnprocessable()->assertJsonValidationErrors(['photo']);

        // Valid upload (PNG)
        $uploadRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => $this->fakePng('alice.png'),
            ])->assertOk();

        $firstUrl = (string) $uploadRes->json('photo_file_url');
        $this->assertStringStartsWith('/api/events/files/part_', $firstUrl);
        $this->assertStringEndsWith('.png', $firstUrl);
        $firstFile = 'events/'.basename($firstUrl);
        Storage::disk('public')->assertExists($firstFile);

        // Serving uploaded photo works cleanly
        $serveRes = $this->get($firstUrl)->assertOk();
        $this->assertStringStartsWith('image/png', (string) $serveRes->headers->get('Content-Type'));

        // Public event endpoint remains untouched (no photo_file_url leak/regression)
        $publicParticipants = $this->getJson("/api/events/{$event->event_id}")
            ->assertOk()
            ->json('participants');
        $this->assertSame(['part_id', 'nickname', 'has_password'], array_keys($publicParticipants[0]));

        // Replace with WEBP -> deletes old PNG
        $replaceRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => $this->fakeWebp('alice.webp'),
            ])->assertOk();

        $secondUrl = (string) $replaceRes->json('photo_file_url');
        $secondFile = 'events/'.basename($secondUrl);
        $this->assertStringEndsWith('.webp', $secondUrl);
        Storage::disk('public')->assertMissing($firstFile);
        Storage::disk('public')->assertExists($secondFile);

        // Delete photo -> removes file and nulls column
        $this->withToken($token)
            ->deleteJson("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo")
            ->assertOk()
            ->assertJsonPath('photo_file_url', null);

        Storage::disk('public')->assertMissing($secondFile);
        $this->assertNull($alice->fresh()->photo_file_url);
    }

    public function test_admin_participant_photo_accepts_serves_replaces_and_deletes_avif(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $alice = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Alice']);
        $token = $this->loginAdmin($event);

        // Upload AVIF
        $uploadRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => $this->fakeAvif('alice.avif'),
            ])->assertOk();

        $avifUrl = (string) $uploadRes->json('photo_file_url');
        $this->assertStringStartsWith('/api/events/files/part_', $avifUrl);
        $this->assertStringEndsWith('.avif', $avifUrl);
        $avifFile = 'events/'.basename($avifUrl);
        Storage::disk('public')->assertExists($avifFile);

        // Serve AVIF
        $serveRes = $this->get($avifUrl)->assertOk();
        $this->assertStringStartsWith('image/avif', (string) $serveRes->headers->get('Content-Type'));

        // Replace AVIF with PNG -> deletes old AVIF
        $pngRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => $this->fakePng('alice.png'),
            ])->assertOk();

        $pngUrl = (string) $pngRes->json('photo_file_url');
        $pngFile = 'events/'.basename($pngUrl);
        $this->assertStringEndsWith('.png', $pngUrl);
        Storage::disk('public')->assertMissing($avifFile);
        Storage::disk('public')->assertExists($pngFile);

        // Replace PNG with second AVIF, then delete
        $secondAvifRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo", [
                'photo' => $this->fakeAvif('alice-2.avif'),
            ])->assertOk();

        $secondAvifUrl = (string) $secondAvifRes->json('photo_file_url');
        $secondAvifFile = 'events/'.basename($secondAvifUrl);
        $this->assertStringEndsWith('.avif', $secondAvifUrl);
        Storage::disk('public')->assertMissing($pngFile);
        Storage::disk('public')->assertExists($secondAvifFile);

        $this->withToken($token)
            ->deleteJson("/api/events/{$event->event_id}/admin/participants/{$alice->part_id}/photo")
            ->assertOk()
            ->assertJsonPath('photo_file_url', null);

        Storage::disk('public')->assertMissing($secondAvifFile);
        $this->assertNull($alice->fresh()->photo_file_url);
    }

    public function test_presentation_crud_validation_and_audio_lifecycle(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $otherEvent = $this->createEvent(['label' => 'Other Event', 'password' => Hash::make('other-secret')]);
        $alice = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Alice']);
        $bob = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Bob', 'giftee' => $alice->part_id]);
        $alice->update(['giftee' => $bob->part_id]);

        // Unauthenticated -> 401
        $this->getJson("/api/events/{$event->event_id}/admin/presentations")->assertUnauthorized();

        $token = $this->loginAdmin($event);

        // Invalid enum values / negative durations / mismatched event_id -> 422
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/presentations", [
                'event_id' => $otherEvent->event_id,
                'reveal_order' => 9,
                'reveal_mode' => 7,
                'reveal_type' => 4,
                'trans_duration_participants' => -10,
                'trans_duration_giftees' => 'fast',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'event_id',
                'reveal_order',
                'reveal_mode',
                'reveal_type',
                'trans_duration_participants',
                'trans_duration_giftees',
            ]);

        // Invalid audio MIME -> 422
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations", [
                'reveal_order' => 0,
                'reveal_mode' => 1,
                'trans_duration_participants' => 500,
                'trans_duration_giftees' => 1500,
                'bkgsong_file' => UploadedFile::fake()->createWithContent('bad.txt', 'not audio'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bkgsong_file']);

        // Create presentation with uploaded WAV audio and explicit reveal_type = 1 (Giftee > Gifter)
        $createRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations", [
                'event_id' => $event->event_id,
                'reveal_order' => 2,
                'reveal_mode' => 3,
                'reveal_type' => 1,
                'trans_duration_participants' => 600,
                'trans_duration_giftees' => 1800,
                'bkgsong_file' => $this->fakeWav('holiday.wav'),
            ])
            ->assertCreated()
            ->assertJsonPath('presentation.reveal_type', 1);

        $presentId = (int) $createRes->json('presentation.present_id');
        $audioUrl = (string) $createRes->json('presentation.bkgsong_file_url');
        $this->assertStringStartsWith('/api/events/files/bkgsong_', $audioUrl);
        $this->assertStringEndsWith('.wav', $audioUrl);
        $audioFile = 'events/'.basename($audioUrl);
        Storage::disk('public')->assertExists($audioFile);

        // Serve uploaded audio cleanly with audio content type & byte-range header
        $audioServe = $this->get($audioUrl)->assertOk();
        $this->assertStringStartsWith('audio/', (string) $audioServe->headers->get('Content-Type'));
        $this->assertSame('bytes', $audioServe->headers->get('Accept-Ranges'));

        // Dashboard includes presentations and participant photo_file_url
        $this->withToken($token)
            ->getJson("/api/events/{$event->event_id}/admin/dashboard")
            ->assertOk()
            ->assertJsonCount(1, 'presentations')
            ->assertJsonPath('presentations.0.present_id', $presentId)
            ->assertJsonPath('participants.0.photo_file_url', null);

        // Viewer endpoint returns presentation, event, and paired participants
        $this->withToken($token)
            ->getJson("/api/events/{$event->event_id}/admin/presentations/{$presentId}")
            ->assertOk()
            ->assertJsonPath('presentation.reveal_order', 2)
            ->assertJsonPath('presentation.reveal_mode', 3)
            ->assertJsonPath('presentation.reveal_type', 1)
            ->assertJsonPath('event.event_id', $event->event_id)
            ->assertJsonCount(2, 'participants');

        // Cross-event token rejected -> 403
        $otherPresentation = Presentation::create([
            'event_id' => $otherEvent->event_id,
            'reveal_order' => 0,
            'reveal_mode' => 0,
            'trans_duration_participants' => 500,
            'trans_duration_giftees' => 1500,
        ]);
        $this->withToken($token)
            ->getJson("/api/events/{$otherEvent->event_id}/admin/presentations/{$otherPresentation->present_id}")
            ->assertForbidden();
        $this->withToken($token)
            ->getJson("/api/events/{$event->event_id}/admin/presentations/{$otherPresentation->present_id}")
            ->assertNotFound();

        // Update presentation to external https URL and reveal_type = 2 (Number Only) -> cleans up previous local file
        $extUrl = 'https://cdn.example.com/christmas-theme.mp3';
        $this->withToken($token)
            ->putJson("/api/events/{$event->event_id}/admin/presentations/{$presentId}", [
                'reveal_order' => 1,
                'reveal_mode' => 4,
                'reveal_type' => 2,
                'trans_duration_participants' => 400,
                'trans_duration_giftees' => 1200,
                'bkgsong_file_url' => $extUrl,
            ])
            ->assertOk()
            ->assertJsonPath('presentation.reveal_order', 1)
            ->assertJsonPath('presentation.reveal_mode', 4)
            ->assertJsonPath('presentation.reveal_type', 2)
            ->assertJsonPath('presentation.bkgsong_file_url', $extUrl);

        // Default reveal_type is 0 when omitted
        $defaultRes = $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/presentations", [
                'reveal_order' => 0,
                'reveal_mode' => 0,
                'trans_duration_participants' => 500,
                'trans_duration_giftees' => 1500,
            ])
            ->assertCreated()
            ->assertJsonPath('presentation.reveal_type', 0);

        $this->withToken($token)
            ->deleteJson("/api/events/{$event->event_id}/admin/presentations/{$defaultRes->json('presentation.present_id')}")
            ->assertOk();

        Storage::disk('public')->assertMissing($audioFile);

        // Replace with new local file and then remove via remove_bkgsong
        $replaceAudioRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations/{$presentId}", [
                'reveal_order' => 1,
                'reveal_mode' => 2,
                'trans_duration_participants' => 500,
                'trans_duration_giftees' => 1500,
                'bkgsong_file' => $this->fakeWav('carol.wav'),
            ])
            ->assertOk();

        $secondAudioFile = 'events/'.basename((string) $replaceAudioRes->json('presentation.bkgsong_file_url'));
        Storage::disk('public')->assertExists($secondAudioFile);

        // Delete presentation -> removes local audio file and DB row
        $this->withToken($token)
            ->deleteJson("/api/events/{$event->event_id}/admin/presentations/{$presentId}")
            ->assertOk()
            ->assertJsonCount(0, 'presentations');

        Storage::disk('public')->assertMissing($secondAudioFile);
        $this->assertDatabaseMissing('presentations', ['present_id' => $presentId]);
    }

    public function test_presentation_sound_effects_upload_validate_replace_remove_and_cleanup(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $token = $this->loginAdmin($event);

        // Invalid MIME for SFX rejected with 422
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations", [
                'reveal_order' => 0,
                'reveal_mode' => 0,
                'reveal_type' => 0,
                'trans_duration_participants' => 500,
                'trans_duration_giftees' => 1500,
                'sfx_participants_file' => UploadedFile::fake()->createWithContent('bad-a.txt', 'nope'),
                'sfx_giftees_file' => UploadedFile::fake()->createWithContent('bad-b.txt', 'nope'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sfx_participants_file', 'sfx_giftees_file']);

        // Upload both Slide A and Slide B SFX on create
        $createRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations", [
                'reveal_order' => 0,
                'reveal_mode' => 1,
                'reveal_type' => 0,
                'trans_duration_participants' => 700,
                'trans_duration_giftees' => 1800,
                'bkgsong_file' => $this->fakeWav('bgm.wav'),
                'sfx_participants_file' => $this->fakeWav('slide-a.wav'),
                'sfx_giftees_file' => $this->fakeWav('slide-b.wav'),
            ])
            ->assertCreated();

        $presentId = (int) $createRes->json('presentation.present_id');
        $bgmUrl = (string) $createRes->json('presentation.bkgsong_file_url');
        $sfxAUrl = (string) $createRes->json('presentation.sfx_participants_file_url');
        $sfxBUrl = (string) $createRes->json('presentation.sfx_giftees_file_url');

        $this->assertStringStartsWith('/api/events/files/sfx_part_', $sfxAUrl);
        $this->assertStringStartsWith('/api/events/files/sfx_giftee_', $sfxBUrl);

        $bgmFile = 'events/'.basename($bgmUrl);
        $sfxAFile = 'events/'.basename($sfxAUrl);
        $sfxBFile = 'events/'.basename($sfxBUrl);

        Storage::disk('public')->assertExists($bgmFile);
        Storage::disk('public')->assertExists($sfxAFile);
        Storage::disk('public')->assertExists($sfxBFile);

        // Both SFX files serve with audio Content-Type and Accept-Ranges: bytes
        foreach ([$sfxAUrl, $sfxBUrl] as $url) {
            $serve = $this->get($url)->assertOk();
            $this->assertStringStartsWith('audio/', (string) $serve->headers->get('Content-Type'));
            $this->assertSame('bytes', $serve->headers->get('Accept-Ranges'));
        }

        // Remove Slide A SFX and switch Slide B SFX to external URL
        $extSfxB = 'https://cdn.example.com/reveal-fanfare.mp3';
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations/{$presentId}", [
                'reveal_order' => 0,
                'reveal_mode' => 1,
                'reveal_type' => 0,
                'trans_duration_participants' => 700,
                'trans_duration_giftees' => 1800,
                'remove_sfx_participants' => '1',
                'sfx_giftees_file_url' => $extSfxB,
            ])
            ->assertOk()
            ->assertJsonPath('presentation.sfx_participants_file_url', null)
            ->assertJsonPath('presentation.sfx_giftees_file_url', $extSfxB);

        Storage::disk('public')->assertMissing($sfxAFile);
        Storage::disk('public')->assertMissing($sfxBFile);
        Storage::disk('public')->assertExists($bgmFile);

        // Upload new local SFX B and verify delete removes both remaining local files
        $reuploadRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/presentations/{$presentId}", [
                'reveal_order' => 0,
                'reveal_mode' => 1,
                'reveal_type' => 0,
                'trans_duration_participants' => 700,
                'trans_duration_giftees' => 1800,
                'sfx_giftees_file' => $this->fakeWav('slide-b-2.wav'),
            ])
            ->assertOk();

        $sfxB2File = 'events/'.basename((string) $reuploadRes->json('presentation.sfx_giftees_file_url'));
        Storage::disk('public')->assertExists($sfxB2File);

        $this->withToken($token)
            ->deleteJson("/api/events/{$event->event_id}/admin/presentations/{$presentId}")
            ->assertOk();

        Storage::disk('public')->assertMissing($bgmFile);
        Storage::disk('public')->assertMissing($sfxB2File);
    }
}
