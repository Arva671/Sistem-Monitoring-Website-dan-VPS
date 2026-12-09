<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\User;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoIndexingTest extends TestCase
{
    use RefreshDatabase;

    public function test_seo_indexing_page_renders_for_authenticated_user(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get('/seo-indexing')
            ->assertOk()
            ->assertSee('Live Indexing &amp; Technical SEO', false);
    }

    public function test_website_compatibility_check_uses_serper_without_google_cse(): void
    {
        Cache::flush();

        config()->set('services.serper.key', 'test-serper-key');
        config()->set('services.serpapi.key', '');

        Http::fake([
            'https://ardata.example.com' => Http::response(
                '<html><head><title>Ardata</title><meta name="description" content="Desc"><link rel="canonical" href="https://ardata.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://ardata.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
            'https://google.serper.dev/search' => Http::response([
                'organic' => [],
            ], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $website = Website::query()->create([
            'name' => 'Ardata SEO Target',
            'url' => 'https://ardata.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'google_index_status' => 'indexed',
        ]);

        $this->actingAs($admin)
            ->post(route('seo.check', $website))
            ->assertRedirect();

        $fresh = $website->fresh();
        $this->assertSame('valid', $fresh->canonical_status);
        $this->assertTrue($fresh->robots_txt_allowed);
        $this->assertSame('deindexed', $fresh->google_index_status);

        $this->assertTrue(
            ErrorLog::query()
                ->where('target_type', 'website')
                ->where('target_id', $website->id)
                ->where('category', 'seo_deindexed')
                ->exists()
        );
    }

    public function test_serper_endpoint_test_returns_indicative_json_result(): void
    {
        config()->set('services.serper.key', 'test-serper-key');

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'organic' => [
                    ['position' => 1, 'title' => 'Ardata Media', 'link' => 'https://ardata.example.com/layanan'],
                ],
            ], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson(route('seo.test-serp'), ['url' => 'https://ardata.example.com/layanan'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('found', true)
            ->assertJsonPath('is_indicative', true)
            ->assertJsonPath('provider', 'serper');
    }
}
