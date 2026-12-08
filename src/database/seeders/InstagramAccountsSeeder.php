<?php

namespace Database\Seeders;

use App\Models\InstagramAccount;
use Illuminate\Database\Seeder;

class InstagramAccountsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['inform.zp', 'tvmtmonline'] as $username) {
            // Never re-enable an existing source or make external API calls while seeding.
            InstagramAccount::firstOrCreate(['username' => $username], [
                'title' => $username,
                'url' => 'https://www.instagram.com/'.$username.'/',
            ]);
        }
    }
}
