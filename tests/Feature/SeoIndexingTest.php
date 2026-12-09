<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\User;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('SEO &amp; Live Indexing Check', false);
    }

    public function test_seo_audit_checks_canonical_robots_and_google_deindex(): void
    {
        config()->set('services.google_cse.api_key', 'test-key');
        config()->set('services.google_cse.cx', 'test-cx');

        Http::fake([
            'https://ardata.example.com' => Http::response(
                '<html><head><link rel="canonical" href="https://ardata.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://ardata.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
            'https://www.googleapis.com/customsearch/v1*' => Http::response([
                'searchInformation' => ['totalResults' => '0'],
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
}
