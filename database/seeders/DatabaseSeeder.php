<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\Participant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Admin password (plaintext): santa123
        $event = Event::firstOrCreate(
            ['event_id' => 1],
            [
                'label' => 'Holiday Secret Santa 2026',
                'password' => Hash::make('santa123'),
                'icon_file_url' => '',
                'bkg_file_url' => '',
                'locked' => 0,
                'closed' => 0,
                'show_giftee_info' => 0,
                'show_giftee_nickname' => 0,
                'description' => 'Welcome to our annual Secret Santa gift exchange! Join below and add a few gift ideas to your wishlist.',
            ],
        );

        $samples = [
            [
                'nickname' => 'Alice',
                'password' => Hash::make('alice123'),
                'wishlist' => "Cozy wool socks\nPour-over coffee beans\nScented candle (vanilla or cedar)",
            ],
            [
                'nickname' => 'Bob',
                'password' => null,
                'wishlist' => "Mechanical keyboard keycaps\nDark chocolate assortment",
            ],
            [
                'nickname' => 'Charlie',
                'password' => Hash::make('charlie123'),
                'wishlist' => "Hardcover sci-fi novel\nInsulated travel mug",
            ],
        ];

        foreach ($samples as $sample) {
            Participant::firstOrCreate(
                [
                    'event_id' => $event->event_id,
                    'nickname' => $sample['nickname'],
                ],
                [
                    'password' => $sample['password'],
                    'wishlist' => $sample['wishlist'],
                    'giftee' => null,
                ],
            );
        }
    }
}
