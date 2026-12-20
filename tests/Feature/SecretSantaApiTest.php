<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Participant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecretSantaApiTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(array $overrides = []): Event
    {
        return Event::create(array_merge([
            'label' => 'Winter Exchange',
            'password' => Hash::make('admin-secret'),
            'icon_file_url' => '',
            'bkg_file_url' => '',
            'locked' => 0,
            'closed' => 0,
            'description' => 'Fun holiday exchange',
        ], $overrides));
    }

    private function loginAdmin(Event $event, string $password = 'admin-secret'): string
    {
        $response = $this->postJson("/api/events/{$event->event_id}/admin/login", [
            'password' => $password,
        ])->assertOk();

        return $response->json('admin_token');
    }

    private function fakePng(string $name = 'test.png'): UploadedFile
    {
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function fakeJpg(string $name = 'test.jpg'): UploadedFile
    {
        $bytes = hex2bin('ffd8ffe000104a46494600010101004800480000ffd9');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function fakeWebp(string $name = 'test.webp'): UploadedFile
    {
        $bytes = hex2bin('524946461a000000574542505650384c0d0000002f000000000710fd8ffe07000000');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    public function test_public_event_endpoint_hides_passwords_and_giftees_and_returns_404(): void
    {
        $event = $this->createEvent();
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Books',
            'giftee' => null,
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Tea',
            'giftee' => $alice->part_id,
        ]);
        $alice->update(['giftee' => $bob->part_id]);

        $response = $this->getJson("/api/events/{$event->event_id}")->assertOk();

        $response->assertJsonPath('event.event_id', $event->event_id);
        $response->assertJsonPath('event.label', 'Winter Exchange');
        $response->assertJsonMissingPath('event.password');
        $response->assertJsonCount(2, 'participants');

        $participants = $response->json('participants');
        $this->assertSame(['part_id', 'nickname', 'has_password'], array_keys($participants[0]));
        $this->assertTrue($participants[0]['has_password']);
        $this->assertFalse($participants[1]['has_password']);

        $this->getJson('/api/events/99999')->assertNotFound();
        $this->getJson('/api/events/not-a-number')->assertNotFound();
    }

    public function test_join_trims_validates_case_insensitive_uniqueness_and_respects_closed_guard(): void
    {
        $event = $this->createEvent();
        $otherEvent = $this->createEvent(['label' => 'Other Event']);

        $res = $this->postJson("/api/events/{$event->event_id}/join", [
            'nickname' => '  Alice  ',
            'wishlist' => 'Warm scarf',
            'password' => 'secret1',
        ])->assertCreated();

        $res->assertJsonPath('participant.nickname', 'Alice');
        $res->assertJsonPath('participant.has_password', true);

        $alice = Participant::where('event_id', $event->event_id)->firstOrFail();
        $this->assertNotSame('secret1', $alice->password);
        $this->assertTrue(Hash::check('secret1', $alice->password));

        // Duplicate with different casing/whitespace rejected with 422
        $this->postJson("/api/events/{$event->event_id}/join", [
            'nickname' => ' aLiCe ',
        ])->assertUnprocessable()->assertJsonValidationErrors(['nickname']);

        // DB unique constraint also rejects case-insensitive duplicate directly
        $this->expectException(UniqueConstraintViolationException::class);
        try {
            DB::table('participants')->insert([
                'event_id' => $event->event_id,
                'nickname' => 'ALICE',
                'password' => null,
                'giftee' => null,
                'wishlist' => null,
            ]);
        } finally {
            // Same nickname in a different event is allowed
            $this->postJson("/api/events/{$otherEvent->event_id}/join", [
                'nickname' => 'alice',
                'password' => '',
            ])->assertCreated()->assertJsonPath('participant.has_password', false);

            // Empty password stores NULL
            $otherAlice = Participant::where('event_id', $otherEvent->event_id)->firstOrFail();
            $this->assertNull($otherAlice->password);

            // Closed event rejects joins with 403
            $event->update(['closed' => 1]);
            $this->postJson("/api/events/{$event->event_id}/join", [
                'nickname' => 'Latecomer',
            ])->assertForbidden();
        }
    }

    public function test_participant_access_and_giftee_reveal_secrecy(): void
    {
        $event = $this->createEvent();
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pass'),
            'wishlist' => 'Alice wishes',
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Bob wishes',
            'giftee' => $alice->part_id,
        ]);
        $alice->update(['giftee' => $bob->part_id]);

        // Password-protected requires valid password
        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access")
            ->assertUnauthorized();
        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'wrong',
        ])->assertUnauthorized();

        // When event is open, giftee is null
        $openAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pass',
        ])->assertOk();
        $openAccess->assertJsonPath('event_closed', 0);
        $openAccess->assertJsonPath('giftee', null);

        // Unprotected participant loads directly
        $bobAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access")
            ->assertOk();
        $bobAccess->assertJsonPath('participant.nickname', 'Bob');
        $bobAccess->assertJsonPath('giftee', null);

        // Closing the event alone does NOT reveal giftee when show_giftee_info = 0
        $event->update(['closed' => 1]);
        $closedHiddenAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pass',
        ])->assertOk();
        $closedHiddenAccess->assertJsonPath('event_closed', 1);
        $closedHiddenAccess->assertJsonPath('show_giftee_info', 0);
        $closedHiddenAccess->assertJsonPath('giftee', null);

        // When show_giftee_info = 1, ONLY giftee part_id and wishlist are revealed (NO nickname)
        $event->update(['show_giftee_info' => 1]);
        $closedAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pass',
        ])->assertOk();

        $closedAccess->assertJsonPath('event_closed', 1);
        $closedAccess->assertJsonPath('show_giftee_info', 1);
        $closedAccess->assertJsonPath('giftee.part_id', $bob->part_id);
        $closedAccess->assertJsonPath('giftee.wishlist', 'Bob wishes');
        $this->assertSame(['part_id', 'wishlist'], array_keys($closedAccess->json('giftee')));
        $this->assertArrayNotHasKey('nickname', $closedAccess->json('giftee'));
    }

    public function test_wishlist_update_enforces_scoped_participant_token(): void
    {
        $event = $this->createEvent();
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Old wish',
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Bob wish',
        ]);

        // Missing token -> 401
        $this->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
            'wishlist' => 'Updated',
        ])->assertUnauthorized();

        $aliceToken = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])->assertOk()->json('access_token');

        $bobToken = $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access")
            ->assertOk()->json('access_token');

        // Bob cannot edit Alice's wishlist -> 403
        $this->withToken($bobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
                'wishlist' => 'Hacked',
            ])->assertForbidden();

        // Alice can edit her own wishlist -> 200
        $this->withToken($aliceToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
                'wishlist' => 'Brand new wishlist',
            ])->assertOk()->assertJsonPath('participant.wishlist', 'Brand new wishlist');

        $this->assertDatabaseHas('participants', [
            'part_id' => $alice->part_id,
            'wishlist' => 'Brand new wishlist',
        ]);
    }

    public function test_admin_auth_is_strict_and_scoped_per_event(): void
    {
        $event1 = $this->createEvent(['label' => 'Event 1']);
        $event2 = $this->createEvent(['label' => 'Event 2', 'password' => Hash::make('other-admin')]);

        // Wrong password -> 401
        $this->postJson("/api/events/{$event1->event_id}/admin/login", [
            'password' => 'wrong',
        ])->assertUnauthorized();

        // No token -> 401
        $this->getJson("/api/events/{$event1->event_id}/admin/dashboard")->assertUnauthorized();

        $token1 = $this->loginAdmin($event1);

        // Token for event1 works on event1
        $this->withToken($token1)
            ->getJson("/api/events/{$event1->event_id}/admin/dashboard")
            ->assertOk()
            ->assertJsonPath('event.event_id', $event1->event_id);

        // Token for event1 rejected on event2 -> 403
        $this->withToken($token1)
            ->getJson("/api/events/{$event2->event_id}/admin/dashboard")
            ->assertForbidden();
    }

    public function test_generate_derangement_lock_and_close_lifecycle(): void
    {
        $event = $this->createEvent();
        $token = $this->loginAdmin($event);

        // 0 participants -> 422
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/generate")
            ->assertUnprocessable();

        // 1 participant -> 422
        $p1 = Participant::create(['event_id' => $event->event_id, 'nickname' => 'One']);
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/generate")
            ->assertUnprocessable();

        // Cannot close before giftees generated -> 422
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close")
            ->assertUnprocessable();

        // Add more participants
        $p2 = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Two']);
        $p3 = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Three']);
        $p4 = Participant::create(['event_id' => $event->event_id, 'nickname' => 'Four']);
        $expectedIds = [$p1->part_id, $p2->part_id, $p3->part_id, $p4->part_id];
        sort($expectedIds);

        // Still cannot close when giftees are NULL
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close")
            ->assertUnprocessable();

        // Run generation multiple times to verify derangement invariant
        for ($round = 0; $round < 10; $round++) {
            $genRes = $this->withToken($token)
                ->postJson("/api/events/{$event->event_id}/admin/generate")
                ->assertOk();

            $rows = $genRes->json('participants');
            $assigned = [];
            foreach ($rows as $row) {
                $this->assertNotNull($row['giftee']);
                $this->assertNotSame($row['part_id'], $row['giftee']);
                $this->assertNotEmpty($row['giftee_nickname']);
                $assigned[] = $row['giftee'];
            }
            sort($assigned);
            $this->assertSame($expectedIds, $assigned);
        }

        // Lock event -> regeneration blocked (403)
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/lock", ['locked' => 1])
            ->assertOk()
            ->assertJsonPath('event.locked', 1);

        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/generate")
            ->assertForbidden();

        // Unlock event -> regeneration allowed again
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/lock", ['locked' => 0])
            ->assertOk()
            ->assertJsonPath('event.locked', 0);

        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/generate")
            ->assertOk();

        // Attempt to send closed=0 rejected with 403
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 0])
            ->assertForbidden();

        // Close event permanently
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 1])
            ->assertOk()
            ->assertJsonPath('event.closed', 1);

        // Cannot reopen, re-close, toggle lock, or regenerate after closing
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 0])
            ->assertForbidden();
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 1])
            ->assertForbidden();
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/lock", ['locked' => 1])
            ->assertForbidden();
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/generate")
            ->assertForbidden();
    }

    public function test_branding_upload_validates_files_names_correctly_and_cleans_up_old_files(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $token = $this->loginAdmin($event);

        // Invalid MIME rejected with 422
        $badFile = UploadedFile::fake()->createWithContent('bad.txt', 'not an image');
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'icon',
                'file' => $badFile,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        // Oversized file (> 5MB) rejected with 422
        $bigFile = UploadedFile::fake()->create('huge.png', 6000, 'image/png');
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'icon',
                'file' => $bigFile,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        // Upload icon PNG
        $pngRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'icon',
                'file' => $this->fakePng('logo.png'),
            ])
            ->assertOk();

        $expectedPng = "events/icon_{$event->event_id}.png";
        $pngRes->assertJsonPath('url', "/api/events/files/icon_{$event->event_id}.png");
        $pngRes->assertJsonPath('event.icon_file_url', "/api/events/files/icon_{$event->event_id}.png");
        Storage::disk('public')->assertExists($expectedPng);

        // Replace icon with WEBP -> old PNG must be deleted
        $webpRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'icon',
                'file' => $this->fakeWebp('logo.webp'),
            ])
            ->assertOk();

        $expectedWebp = "events/icon_{$event->event_id}.webp";
        $webpRes->assertJsonPath('url', "/api/events/files/icon_{$event->event_id}.webp");
        Storage::disk('public')->assertMissing($expectedPng);
        Storage::disk('public')->assertExists($expectedWebp);

        // Upload background JPG
        $jpgRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'bkg',
                'file' => $this->fakeJpg('banner.jpg'),
            ])
            ->assertOk();

        $expectedJpg = "events/bkg_{$event->event_id}.jpg";
        $jpgRes->assertJsonPath('url', "/api/events/files/bkg_{$event->event_id}.jpg");
        $jpgRes->assertJsonPath('event.bkg_file_url', "/api/events/files/bkg_{$event->event_id}.jpg");
        Storage::disk('public')->assertExists($expectedJpg);

        // Replace background with PNG -> old JPG must be deleted
        $bkgPngRes = $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'bkg',
                'file' => $this->fakePng('banner.png'),
            ])
            ->assertOk();

        $expectedBkgPng = "events/bkg_{$event->event_id}.png";
        $bkgPngRes->assertJsonPath('url', "/api/events/files/bkg_{$event->event_id}.png");
        Storage::disk('public')->assertMissing($expectedJpg);
        Storage::disk('public')->assertExists($expectedBkgPng);
    }

    public function test_supports_2a_and_2b_bcrypt_hash_prefixes_for_admin_and_participant_access(): void
    {
        foreach (['$2a$', '$2b$'] as $prefix) {
            $adminHash = substr_replace(Hash::make('admin-pw'), $prefix, 0, 4);
            $partHash = substr_replace(Hash::make('part-pw'), $prefix, 0, 4);

            $event = $this->createEvent(['password' => $adminHash]);
            $participant = Participant::create([
                'event_id' => $event->event_id,
                'nickname' => 'Kim_'.trim($prefix, '$'),
                'password' => $partHash,
                'wishlist' => 'Coffee',
            ]);

            $this->postJson("/api/events/{$event->event_id}/admin/login", [
                'password' => 'wrong',
            ])->assertUnauthorized();

            $this->postJson("/api/events/{$event->event_id}/admin/login", [
                'password' => 'admin-pw',
            ])->assertOk()->assertJsonStructure(['admin_token']);

            $this->postJson("/api/events/{$event->event_id}/participants/{$participant->part_id}/access", [
                'password' => 'wrong',
            ])->assertUnauthorized();

            $this->postJson("/api/events/{$event->event_id}/participants/{$participant->part_id}/access", [
                'password' => 'part-pw',
            ])->assertOk()->assertJsonPath('participant.wishlist', 'Coffee');
        }
    }

    public function test_admin_giftee_nickname_visibility_toggle_and_reveal_behavior(): void
    {
        $event = $this->createEvent();
        $otherEvent = $this->createEvent(['label' => 'Other Event', 'password' => Hash::make('other-secret')]);
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Alice wishes',
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Bob wishes',
            'giftee' => $alice->part_id,
        ]);
        $alice->update(['giftee' => $bob->part_id]);

        // Defaults to 0 on public and admin endpoints
        $this->getJson("/api/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('event.show_giftee_nickname', 0);

        // Requires admin auth and is scoped per event
        $this->patchJson("/api/events/{$event->event_id}/admin/giftee-nickname-visibility", [
            'show_giftee_nickname' => 1,
        ])->assertUnauthorized();

        $token = $this->loginAdmin($event);
        $this->withToken($token)
            ->getJson("/api/events/{$event->event_id}/admin/dashboard")
            ->assertOk()
            ->assertJsonPath('event.show_giftee_nickname', 0);

        $this->withToken($token)
            ->patchJson("/api/events/{$otherEvent->event_id}/admin/giftee-nickname-visibility", [
                'show_giftee_nickname' => 1,
            ])->assertForbidden();

        // Toggle on while open -> giftee still hidden until closed
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-nickname-visibility", [
                'show_giftee_nickname' => 1,
            ])->assertOk()->assertJsonPath('event.show_giftee_nickname', 1);

        $this->getJson("/api/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('event.show_giftee_nickname', 1);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('show_giftee_nickname', 1)
            ->assertJsonPath('giftee', null);

        // Close event with show_giftee_nickname = 1 but show_giftee_info = 0 -> giftee still null
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 1])
            ->assertOk()
            ->assertJsonPath('event.closed', 1)
            ->assertJsonPath('event.show_giftee_info', 0)
            ->assertJsonPath('event.show_giftee_nickname', 1);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('event_closed', 1)
            ->assertJsonPath('show_giftee_info', 0)
            ->assertJsonPath('show_giftee_nickname', 1)
            ->assertJsonPath('giftee', null);

        // Enable show_giftee_info = 1 -> nickname IS included
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 1,
            ])->assertOk()->assertJsonPath('event.show_giftee_info', 1);

        $shownAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])->assertOk();

        $shownAccess->assertJsonPath('event_closed', 1);
        $shownAccess->assertJsonPath('show_giftee_info', 1);
        $shownAccess->assertJsonPath('show_giftee_nickname', 1);
        $shownAccess->assertJsonPath('giftee.part_id', $bob->part_id);
        $shownAccess->assertJsonPath('giftee.wishlist', 'Bob wishes');
        $shownAccess->assertJsonPath('giftee.nickname', 'Bob');

        // Toggle back off AFTER closing -> nickname omitted again
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-nickname-visibility", [
                'show_giftee_nickname' => 0,
            ])->assertOk()->assertJsonPath('event.show_giftee_nickname', 0);

        $hiddenAccess = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])->assertOk();

        $hiddenAccess->assertJsonPath('show_giftee_nickname', 0);
        $this->assertSame(['part_id', 'wishlist'], array_keys($hiddenAccess->json('giftee')));
        $this->assertArrayNotHasKey('nickname', $hiddenAccess->json('giftee'));
    }

    public function test_wishlist_cannot_be_edited_when_event_is_closed(): void
    {
        $event = $this->createEvent();
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Original wish',
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Bob wish',
            'giftee' => $alice->part_id,
        ]);
        $alice->update(['giftee' => $bob->part_id]);

        $aliceToken = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])->assertOk()->json('access_token');

        $bobToken = $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access")
            ->assertOk()->json('access_token');

        $event->update(['closed' => 1]);

        // Unauthenticated -> 401
        $this->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
            'wishlist' => 'Unauthorized edit',
        ])->assertUnauthorized();

        // Wrong participant -> 403
        $this->withToken($bobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
                'wishlist' => 'Hacked edit',
            ])->assertForbidden();

        // Valid owner token -> 403 because event is closed
        $this->withToken($aliceToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/wishlist", [
                'wishlist' => 'Late edit',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'This event is closed. Wishlists can no longer be edited.');

        $this->assertDatabaseHas('participants', [
            'part_id' => $alice->part_id,
            'wishlist' => 'Original wish',
        ]);
    }

    public function test_participant_without_password_can_add_password_later(): void
    {
        $event = $this->createEvent();
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Initial wish',
        ]);
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Alice wish',
        ]);

        // Missing token -> 401
        $this->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/password", [
            'password' => 'bob-new-pw',
        ])->assertUnauthorized();

        $aliceToken = $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])->assertOk()->json('access_token');

        $oldBobToken = $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access")
            ->assertOk()->json('access_token');

        // Another participant's token -> 403
        $this->withToken($aliceToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/password", [
                'password' => 'hijack-pw',
            ])->assertForbidden();

        // Empty password -> 422
        $this->withToken($oldBobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/password", [
                'password' => '',
            ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Setting password succeeds and returns a fresh token
        $setRes = $this->withToken($oldBobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/password", [
                'password' => 'bob-new-pw',
            ])->assertOk();

        $setRes->assertJsonPath('participant.has_password', true);
        $newBobToken = $setRes->json('access_token');
        $this->assertNotEmpty($newBobToken);

        $bob->refresh();
        $this->assertNotSame('bob-new-pw', $bob->password);
        $this->assertTrue(Hash::check('bob-new-pw', $bob->password));

        // Old token is invalidated -> 401
        $this->withToken($oldBobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/wishlist", [
                'wishlist' => 'Should fail',
            ])->assertUnauthorized();

        // New token works for wishlist update while event is open
        $this->withToken($newBobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/wishlist", [
                'wishlist' => 'Updated with new token',
            ])->assertOk()->assertJsonPath('participant.wishlist', 'Updated with new token');

        // Subsequent access requires the new password
        $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access")
            ->assertUnauthorized();
        $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access", [
            'password' => 'wrong-pw',
        ])->assertUnauthorized();
        $this->postJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/access", [
            'password' => 'bob-new-pw',
        ])->assertOk()->assertJsonPath('participant.has_password', true);

        // Calling setPassword again when already set -> 409 Conflict
        $this->withToken($newBobToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$bob->part_id}/password", [
                'password' => 'another-pw',
            ])->assertStatus(409);

        // Adding a password also works when the event is closed
        $event->update(['closed' => 1]);
        $carol = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Carol',
            'password' => null,
            'wishlist' => 'Carol wish',
        ]);
        $carolToken = $this->postJson("/api/events/{$event->event_id}/participants/{$carol->part_id}/access")
            ->assertOk()->json('access_token');

        $this->withToken($carolToken)
            ->putJson("/api/events/{$event->event_id}/participants/{$carol->part_id}/password", [
                'password' => 'carol-pw',
            ])->assertOk()->assertJsonPath('participant.has_password', true);
    }

    public function test_routes_also_work_without_api_prefix_for_subpath_alias_deployments(): void
    {
        $event = $this->createEvent();
        Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => null,
            'wishlist' => 'Books',
        ]);

        $this->getJson("/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('event.event_id', $event->event_id)
            ->assertJsonCount(1, 'participants');

        $this->getJson('/events/99999')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function test_raw_event_file_route_serves_images_and_blocks_traversal(): void
    {
        Storage::fake('public');

        $event = $this->createEvent();
        $token = $this->loginAdmin($event);

        $rawPngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $this->withToken($token)
            ->post("/api/events/{$event->event_id}/admin/upload", [
                'type' => 'icon',
                'file' => UploadedFile::fake()->createWithContent('icon.png', $rawPngBytes),
            ])
            ->assertOk()
            ->assertJsonPath('url', "/api/events/files/icon_{$event->event_id}.png");

        foreach ([
            "/api/events/files/icon_{$event->event_id}.png",
            "/events/files/icon_{$event->event_id}.png",
            "/api/events/files/events/icon_{$event->event_id}.png",
        ] as $fileUrl) {
            $res = $this->get($fileUrl)->assertOk();
            $this->assertStringStartsWith('image/png', (string) $res->headers->get('Content-Type'));
            $this->assertSame($rawPngBytes, $res->streamedContent());
        }

        // Legacy /storage/events/... DB URL is normalized on public event endpoint
        $event->update(['icon_file_url' => "/storage/events/icon_{$event->event_id}.png"]);
        $this->getJson("/api/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('event.icon_file_url', "/api/events/files/icon_{$event->event_id}.png");

        // Missing file, traversal, and disallowed extensions -> 404
        $this->get('/api/events/files/missing_999.png')->assertNotFound();
        $this->get('/api/events/files/../.env')->assertNotFound();
        $this->get('/api/events/files/..%2F.env')->assertNotFound();
        $this->get('/api/events/files/secret.php')->assertNotFound();
    }

    public function test_show_giftee_info_flag_controls_reveal_independently_of_closed(): void
    {
        $event = $this->createEvent();
        $otherEvent = $this->createEvent(['label' => 'Other Event', 'password' => Hash::make('other-secret')]);
        $alice = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Alice',
            'password' => Hash::make('alice-pw'),
            'wishlist' => 'Alice wishes',
        ]);
        $bob = Participant::create([
            'event_id' => $event->event_id,
            'nickname' => 'Bob',
            'password' => null,
            'wishlist' => 'Bob wishes',
            'giftee' => $alice->part_id,
        ]);
        $alice->update(['giftee' => $bob->part_id]);

        // Defaults to 0 on public endpoint
        $this->getJson("/api/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('event.show_giftee_info', 0);

        // Requires admin auth (401)
        $this->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
            'show_giftee_info' => 1,
        ])->assertUnauthorized();

        $token = $this->loginAdmin($event);

        // Defaults to 0 on admin dashboard
        $this->withToken($token)
            ->getJson("/api/events/{$event->event_id}/admin/dashboard")
            ->assertOk()
            ->assertJsonPath('event.show_giftee_info', 0);

        // Scoped per event (403)
        $this->withToken($token)
            ->patchJson("/api/events/{$otherEvent->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 1,
            ])->assertForbidden();

        // Toggle on while event is still OPEN (closed = 0) -> reveals giftee
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 1,
            ])->assertOk()->assertJsonPath('event.show_giftee_info', 1);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('event_closed', 0)
            ->assertJsonPath('show_giftee_info', 1)
            ->assertJsonPath('giftee.part_id', $bob->part_id)
            ->assertJsonPath('giftee.wishlist', 'Bob wishes');

        // Toggle back off while still open -> hides giftee again
        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 0,
            ])->assertOk()->assertJsonPath('event.show_giftee_info', 0);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('show_giftee_info', 0)
            ->assertJsonPath('giftee', null);

        // Close event -> can still toggle show_giftee_info on and off
        $this->withToken($token)
            ->postJson("/api/events/{$event->event_id}/admin/close", ['closed' => 1])
            ->assertOk()
            ->assertJsonPath('event.closed', 1);

        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 1,
            ])->assertOk()->assertJsonPath('event.show_giftee_info', 1);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('event_closed', 1)
            ->assertJsonPath('show_giftee_info', 1)
            ->assertJsonPath('giftee.part_id', $bob->part_id);

        $this->withToken($token)
            ->patchJson("/api/events/{$event->event_id}/admin/giftee-info-visibility", [
                'show_giftee_info' => 0,
            ])->assertOk()->assertJsonPath('event.show_giftee_info', 0);

        $this->postJson("/api/events/{$event->event_id}/participants/{$alice->part_id}/access", [
            'password' => 'alice-pw',
        ])
            ->assertOk()
            ->assertJsonPath('event_closed', 1)
            ->assertJsonPath('show_giftee_info', 0)
            ->assertJsonPath('giftee', null);
    }
}
