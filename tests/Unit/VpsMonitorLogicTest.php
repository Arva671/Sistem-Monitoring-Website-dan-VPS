<?php

namespace Tests\Unit;

use App\Services\FonnteService;
use App\Services\IncidentService;
use App\Services\VpsMonitorService;
use PHPUnit\Framework\TestCase;

class VpsMonitorLogicTest extends TestCase
{
    public function test_vps_status_evaluation_respects_warning_and_critical_thresholds(): void
    {
        $service = new VpsMonitorService(new IncidentService(new FonnteService));

        $this->assertSame('aman', $service->evaluateStatus(32.0, 58.0, 49.0, 85));
        $this->assertSame('warning', $service->evaluateStatus(68.0, 85.0, 49.0, 85));
        $this->assertSame('penuh', $service->evaluateStatus(68.0, 84.0, 92.0, 85));
        $this->assertSame('penuh', $service->evaluateStatus(95.0, 40.0, 40.0, 95));
    }
}
