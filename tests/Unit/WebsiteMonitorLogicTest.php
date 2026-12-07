<?php

namespace Tests\Unit;

use App\Models\VpsServer;
use App\Models\Website;
use App\Services\FonnteService;
use App\Services\IncidentService;
use App\Services\WebsiteMonitorService;
use Carbon\Carbon;
use Tests\TestCase;

class WebsiteMonitorLogicTest extends TestCase
{
    private WebsiteMonitorService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new WebsiteMonitorService(new IncidentService(new FonnteService));
    }

    public function test_html_content_validation_flags_blank_and_suspended_pages(): void
    {
        $blank = $this->service->validateHtmlContent('   ');
        $this->assertFalse($blank['valid']);

        $suspended = $this->service->validateHtmlContent('<html><body><h1>Account Suspended</h1></body></html>');
        $this->assertFalse($suspended['valid']);

        $valid = $this->service->validateHtmlContent('<html><body><div id="app">PT Ardata Media</div></body></html>', 'Ardata Media');
        $this->assertTrue($valid['valid']);

        $missingKeyword = $this->service->validateHtmlContent('<html><body><h1>Selamat Datang</h1></body></html>', 'Ardata Media');
        $this->assertFalse($missingKeyword['valid']);
    }

    public function test_meta_refresh_url_extraction_resolves_external_and_relative_targets(): void
    {
        $html = '<html><head><meta http-equiv="refresh" content="0;url=https://domain-asing.xyz/promo"></head></html>';
        $this->assertSame('https://domain-asing.xyz/promo', $this->service->extractMetaRefreshUrl($html, 'https://ardatamedia.co.id'));

        $relativeHtml = '<html><head><meta content="2;url=/beranda" http-equiv="refresh"></head></html>';
        $this->assertSame('https://ardatamedia.co.id/beranda', $this->service->extractMetaRefreshUrl($relativeHtml, 'https://ardatamedia.co.id'));

        $normalHtml = '<html><head><title>Normal</title></head><body>OK</body></html>';
        $this->assertNull($this->service->extractMetaRefreshUrl($normalHtml, 'https://ardatamedia.co.id'));
    }

    public function test_tech_stack_detection_identifies_common_stacks(): void
    {
        $this->assertSame(
            'WordPress',
            $this->service->detectTechStack([], '<link rel="stylesheet" href="/wp-content/themes/app.css">')
        );
        $this->assertSame(
            'Next.js',
            $this->service->detectTechStack([], '<script src="/_next/static/chunks/main.js"></script>')
        );
        $this->assertSame(
            'Node.js',
            $this->service->detectTechStack(['X-Powered-By' => ['Express']], '<html></html>')
        );
        $this->assertSame(
            'Laravel',
            $this->service->detectTechStack(['Set-Cookie' => ['laravel_session=abc']], '<html></html>')
        );
    }

    public function test_schedule_due_logic_respects_active_flag_and_interval(): void
    {
        $now = Carbon::parse('2026-12-07 14:30:00');

        $neverChecked = new Website(['is_active' => true, 'check_interval_minutes' => 5, 'last_checked_at' => null]);
        $this->assertTrue($neverChecked->isDueForCheck($now));

        $paused = new Website(['is_active' => false, 'check_interval_minutes' => 5, 'last_checked_at' => null]);
        $this->assertFalse($paused->isDueForCheck($now));

        $recentlyChecked = new Website([
            'is_active' => true,
            'check_interval_minutes' => 15,
            'last_checked_at' => Carbon::parse('2026-12-07 14:20:00'),
        ]);
        $this->assertFalse($recentlyChecked->isDueForCheck($now));

        $dueVps = new VpsServer([
            'is_active' => true,
            'check_interval_minutes' => 5,
            'last_checked_at' => Carbon::parse('2026-12-07 14:25:00'),
        ]);
        $this->assertTrue($dueVps->isDueForCheck($now));
    }
}
