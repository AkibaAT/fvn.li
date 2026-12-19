<?php

declare(strict_types=1);

use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerDeniedUrl;
use App\Models\DiscordServerGameOverride;
use App\Models\DiscordServerGameVote;
use App\Models\Game;
use App\Services\Discord\DiscordRoutingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

function createFvnBotFixtureDir(): string
{
    $dir = sys_get_temp_dir() . '/fvn-bot-import-test-' . uniqid('', true);
    File::makeDirectory("{$dir}/vns", 0755, true);
    File::makeDirectory("{$dir}/vn_global", 0755, true);

    return $dir;
}

describe('discord:import-fvn-bot command', function () {
    test('dry-run reports matches without writing', function () {
        $dir = createFvnBotFixtureDir();

        try {
            $visibleItch = Game::factory()->create([
                'name' => 'Visible Itch VN',
                'slug' => 'visible-itch-vn',
                'platform' => 'itch_io',
                'url' => ['itch_io' => 'https://creator.itch.io/visible-itch-vn'],
                'is_visible' => true,
            ]);

            $hiddenStub = Game::factory()->create([
                'name' => 'Hidden Stub VN',
                'slug' => 'hidden-stub-vn',
                'platform' => 'itch_io',
                'url' => ['itch_io' => 'https://stubdev.itch.io/hidden-stub-vn'],
                'is_visible' => false,
            ]);

            $steamGame = Game::factory()->create([
                'name' => 'Steam VN',
                'slug' => 'steam-vn',
                'platform' => 'steam',
                'itch_id' => null,
                'steam_app_id' => 123456,
                'url' => ['steam' => 'https://store.steampowered.com/app/123456/Steam_VN/'],
                'is_visible' => true,
            ]);

            File::put("{$dir}/vns/visible-itch-vn.json", '{"Name":"Visible Itch VN","Description":"Desc","Page_url":"https://creator.itch.io/visible-itch-vn/","Thumbnail_url":"https://img.example/1.png","Likes":[900719925474099311,"428648063905562664"],"Dislikes":["120894846033461248"],"Author_Name":"Creator","Last_Update_Date":1748742485.5,"Android_Support":"Yes","Project_Status":"Ongoing","Disable_FVN_Li":true}');
            File::put("{$dir}/vns/hidden-stub-vn.json", json_encode([
                'Name' => 'Hidden Stub VN',
                'Page_url' => 'https://stubdev.itch.io/hidden-stub-vn',
                'Likes' => ['111111111111111111'],
                'Dislikes' => [],
                'Project_Status' => 'Finished',
            ]));
            File::put("{$dir}/vns/steam-vn.json", json_encode([
                'Name' => 'Steam VN',
                'Page_url' => 'https://store.steampowered.com/app/123456/Different_Title_Slug/?curator=1',
                'Likes' => ['222222222222222222'],
                'Dislikes' => [],
                'Project_Status' => 'Finished',
            ]));
            File::put("{$dir}/vns/patreon-vn.json", json_encode([
                'Name' => 'Patreon Only VN',
                'Description' => 'Only on Patreon',
                'Page_url' => 'https://www.patreon.com/patreononlyvn',
                'Thumbnail_url' => 'https://img.example/p.png',
                'Author_Name' => 'PatreonDev',
                'Likes' => ['333333333333333333'],
                'Dislikes' => ['444444444444444444'],
                'Last_Update_Date' => 1740000000,
                'Android_Support' => 'True',
                'Project_Status' => 'Ongoing',
            ]));
            File::put("{$dir}/vns/unmatched-itch.json", json_encode([
                'Name' => 'Missing Itch VN',
                'Page_url' => 'https://unknown.itch.io/missing-itch',
                'Likes' => ['555555555555555555'],
                'Dislikes' => [],
                'Project_Status' => 'Ongoing',
            ]));

            File::put("{$dir}/vns/adjacent-steam.json", json_encode([
                'Name' => 'Adjacent RPG',
                'Page_url' => 'https://store.steampowered.com/app/999999/Adjacent_RPG/',
                'Likes' => ['666666666666666666'],
                'Dislikes' => [],
                'Project_Status' => 'Finished',
            ]));

            File::put("{$dir}/vn_global/entries.json", json_encode([
                ['visible-itch-vn', 'hidden-stub-vn', 'steam-vn', 'patreon-vn', 'unmatched-itch', 'adjacent-steam'],
                [
                    'visible-itch-vn' => '1092898792136769586-1001',
                    'hidden-stub-vn' => '1092898848764071966-1002',
                    'steam-vn' => '1092898848764071966-1003',
                    'patreon-vn' => '1092898792136769586-1004',
                    'unmatched-itch' => '1092898792136769586-1005',
                    'adjacent-steam' => '1092899070332379196-1006',
                ],
                [],
            ]));
            File::put("{$dir}/vn_global/abbreviations.json", json_encode([
                'visible-itch-vn' => ['VIV', 'Visible Itch VN', 'visible-itch-vn', 'viv'],
                'patreon-vn' => ['POV'],
            ]));
            File::put("{$dir}/vn_global/tags.json", json_encode([
                'visible-itch-vn' => ['Sci-Fi', 'AI'],
                'patreon-vn' => ['Fantasy'],
            ]));
            File::put("{$dir}/vn_global/denied_entries.json", json_encode([
                [
                    'id' => null,
                    'name' => null,
                    'url' => 'https://denied.itch.io/bad-entry/',
                    'reason' => 'Not a VN',
                    'deniedBy' => '999999999999999999',
                    'deniedAt' => 1740000000000,
                    'requesterId' => '888888888888888888',
                ],
            ]));

            $this->artisan('discord:import-fvn-bot', [
                '--path' => $dir,
                '--dry-run' => true,
            ])->assertSuccessful();

            expect(DB::table('discord_server_games')->count())->toBe(0);
            expect(DiscordServerGameVote::count())->toBe(0);
            expect(DiscordServerCustomEntry::count())->toBe(0);
            expect(DiscordServerDeniedUrl::count())->toBe(0);

            $server = DiscordServer::factory()->create();

            $this->artisan('discord:import-fvn-bot', [
                '--path' => $dir,
                '--server' => $server->discord_server_id,
            ])->assertSuccessful();

            $meta = DB::table('discord_server_games')
                ->where('discord_server_id', $server->id)
                ->where('game_id', $visibleItch->id)
                ->first();

            expect($meta)->not->toBeNull();
            expect(json_decode($meta->abbreviations, true))->toBe(['VIV']);
            expect(json_decode($meta->discord_tags, true))->toBe(['Sci-Fi', 'AI']);
            expect((bool) $meta->is_fvn_li_link_disabled)->toBeTrue();
            expect($meta->last_announced_at)->not->toBeNull();

            $bigIntVote = DiscordServerGameVote::query()
                ->where('discord_server_id', $server->id)
                ->where('game_id', $visibleItch->id)
                ->where('discord_user_id', '900719925474099311')
                ->first();
            expect($bigIntVote)->not->toBeNull();
            expect($bigIntVote->vote)->toBe(DiscordServerGameVote::LIKE);

            expect(DB::table('discord_server_games')
                ->where('discord_server_id', $server->id)
                ->whereIn('game_id', [$hiddenStub->id, $steamGame->id])
                ->count())->toBe(2);

            $custom = DiscordServerCustomEntry::where('discord_server_id', $server->id)
                ->where('slug', 'patreon-vn')
                ->first();
            expect($custom)->not->toBeNull();
            expect($custom->has_android_support)->toBeTrue();
            expect($custom->status)->toBe('In development');
            expect($custom->abbreviations)->toBe(['POV']);
            expect($custom->discord_tags)->toBe(['Fantasy']);
            expect($custom->likesCount())->toBe(1);
            expect($custom->dislikesCount())->toBe(1);

            $adjacentCustom = DiscordServerCustomEntry::where('discord_server_id', $server->id)
                ->where('slug', 'adjacent-steam')
                ->first();
            expect($adjacentCustom)->not->toBeNull();
            expect($adjacentCustom->content_type)->toBe('adjacent');
            expect($adjacentCustom->likesCount())->toBe(1);

            expect(DiscordServerCustomEntry::where('slug', 'unmatched-itch')->exists())->toBeFalse();

            $denied = DiscordServerDeniedUrl::where('discord_server_id', $server->id)->first();
            expect($denied)->not->toBeNull();
            expect($denied->normalized_url)->toBe('denied.itch.io/bad-entry');
            expect($denied->reason)->toBe('Not a VN');

            $this->artisan('discord:import-fvn-bot', [
                '--path' => $dir,
                '--server' => (string) $server->id,
            ])->assertSuccessful();

            expect(DiscordServerGameVote::where('discord_server_id', $server->id)->count())->toBe(8);
            expect(DiscordServerCustomEntry::where('discord_server_id', $server->id)->count())->toBe(2);
            expect(DiscordServerDeniedUrl::where('discord_server_id', $server->id)->count())->toBe(1);
        } finally {
            File::deleteDirectory($dir);
        }
    });

    test('import classifies matched hidden adjacent stubs and preserves legacy channel overrides without duplicating routes', function () {
        $dir = createFvnBotFixtureDir();

        try {
            $server = DiscordServer::factory()->create([
                'is_active' => true,
                'bot_present' => true,
                'available_channels' => [
                    ['id' => 'c-wip', 'name' => 'vn-wip', 'type' => 0, 'nsfw' => true],
                    ['id' => 'c-fin', 'name' => 'vn-finished', 'type' => 0, 'nsfw' => true],
                    ['id' => 'c-und', 'name' => 'vn-undetermined', 'type' => 0, 'nsfw' => true],
                    ['id' => 'c-adj', 'name' => 'adjacent-games', 'type' => 0, 'nsfw' => true],
                    ['id' => 'c-oth', 'name' => 'other-novels', 'type' => 0, 'nsfw' => true],
                ],
            ]);

            $this->artisan('discord:configure-fvn-server', [
                '--server' => $server->discord_server_id,
                '--wip-channel' => 'c-wip',
                '--finished-channel' => 'c-fin',
                '--undetermined-channel' => 'c-und',
                '--adjacent-channel' => 'c-adj',
                '--other-channel' => 'c-oth',
            ])->assertSuccessful();

            $mismatchedStatusGame = Game::factory()->create([
                'name' => 'Ongoing In Undetermined',
                'slug' => 'ongoing-in-undetermined',
                'platform' => 'itch_io',
                'status' => 'In development',
                'url' => ['itch_io' => 'https://dev.itch.io/ongoing-in-undetermined'],
                'is_visible' => true,
            ]);

            $hiddenAdjacentStub = Game::factory()->create([
                'name' => 'Hidden Adjacent Stub',
                'slug' => 'hidden-adjacent-stub',
                'platform' => 'itch_io',
                'content_type' => 'visual_novel',
                'url' => ['itch_io' => 'https://dev.itch.io/hidden-adjacent-stub'],
                'is_visible' => false,
            ]);

            File::put("{$dir}/vns/ongoing-in-undetermined.json", json_encode([
                'Name' => 'Ongoing In Undetermined',
                'Page_url' => 'https://dev.itch.io/ongoing-in-undetermined',
                'Likes' => [],
                'Dislikes' => [],
                'Project_Status' => 'Undetermined',
            ]));
            File::put("{$dir}/vns/hidden-adjacent-stub.json", json_encode([
                'Name' => 'Hidden Adjacent Stub',
                'Page_url' => 'https://dev.itch.io/hidden-adjacent-stub',
                'Likes' => [],
                'Dislikes' => [],
                'Project_Status' => 'Ongoing',
            ]));
            File::put("{$dir}/vn_global/entries.json", json_encode([
                ['ongoing-in-undetermined', 'hidden-adjacent-stub'],
                [
                    'ongoing-in-undetermined' => '1092898999637381201-2001',
                    'hidden-adjacent-stub' => '1092899070332379196-2002',
                ],
                [],
            ]));

            $this->artisan('discord:import-fvn-bot', [
                '--path' => $dir,
                '--server' => $server->discord_server_id,
            ])->assertSuccessful();

            $hiddenAdjacentStub->refresh();
            expect($hiddenAdjacentStub->content_type)->toBe('adjacent')
                ->and($hiddenAdjacentStub->is_visible)->toBeFalse()
                ->and(Game::publicContent()->whereKey($hiddenAdjacentStub->id)->exists())->toBeFalse();

            $override = DiscordServerGameOverride::where('discord_server_id', $server->id)
                ->where('game_id', $mismatchedStatusGame->id)
                ->first();
            expect($override)->not->toBeNull()
                ->and($override->channel_id)->toBe('c-und');

            $routing = app(DiscordRoutingService::class)
                ->evaluateRoutes($server->fresh('config'), $mismatchedStatusGame->fresh('tags'), 'new_game');
            expect(array_keys($routing->targetChannels))->toBe(['c-und']);

            $adjRouting = app(DiscordRoutingService::class)
                ->evaluateRoutes($server->fresh('config'), $hiddenAdjacentStub->fresh('tags'), 'new_game');
            expect(array_keys($adjRouting->targetChannels))->toBe(['c-adj']);
        } finally {
            File::deleteDirectory($dir);
        }
    });

    test('itch.io import never matches a different developer subdomain by game path slug alone', function () {
        $dir = createFvnBotFixtureDir();

        try {
            $server = DiscordServer::factory()->create();

            $devAStub = Game::factory()->create([
                'name' => 'Dev A Demo',
                'slug' => 'demo',
                'platform' => 'itch_io',
                'content_type' => 'visual_novel',
                'url' => ['itch_io' => 'https://deva.itch.io/demo'],
                'is_visible' => false,
            ]);

            $devBGame = Game::factory()->create([
                'name' => 'Dev B Same Creator Subpath',
                'slug' => 'subpath-vn',
                'platform' => 'itch_io',
                'content_type' => 'visual_novel',
                'url' => ['itch_io' => 'https://samecreator.itch.io/subpath-vn'],
                'is_visible' => true,
            ]);

            File::put("{$dir}/vns/devb-demo.json", json_encode([
                'Name' => 'Dev B Demo',
                'Page_url' => 'https://devb.itch.io/demo',
                'Likes' => ['111111111111111111'],
                'Dislikes' => [],
                'Project_Status' => 'Ongoing',
            ]));
            File::put("{$dir}/vns/subpath-vn.json", json_encode([
                'Name' => 'Dev B Same Creator Subpath',
                'Page_url' => 'https://samecreator.itch.io/subpath-vn/purchase',
                'Likes' => ['222222222222222222'],
                'Dislikes' => [],
                'Project_Status' => 'Ongoing',
            ]));
            File::put("{$dir}/vn_global/entries.json", json_encode([
                ['devb-demo', 'subpath-vn'],
                [
                    'devb-demo' => '1092899070332379196-3001',
                    'subpath-vn' => '1092898792136769586-3002',
                ],
                [],
            ]));
            File::put("{$dir}/vn_global/tags.json", json_encode([
                'devb-demo' => ['WrongTag'],
            ]));

            $this->artisan('discord:import-fvn-bot', [
                '--path' => $dir,
                '--server' => $server->discord_server_id,
            ])->assertSuccessful();

            $devAStub->refresh();
            expect($devAStub->content_type)->toBe('visual_novel')
                ->and(DB::table('discord_server_games')->where('discord_server_id', $server->id)->where('game_id', $devAStub->id)->exists())->toBeFalse()
                ->and(DiscordServerGameVote::where('discord_server_id', $server->id)->where('game_id', $devAStub->id)->count())->toBe(0);

            expect(DiscordServerCustomEntry::where('discord_server_id', $server->id)->where('slug', 'devb-demo')->exists())->toBeTrue();

            expect(DB::table('discord_server_games')->where('discord_server_id', $server->id)->where('game_id', $devBGame->id)->exists())->toBeTrue()
                ->and(DiscordServerGameVote::where('discord_server_id', $server->id)->where('game_id', $devBGame->id)->count())->toBe(1);
        } finally {
            File::deleteDirectory($dir);
        }
    });
});
