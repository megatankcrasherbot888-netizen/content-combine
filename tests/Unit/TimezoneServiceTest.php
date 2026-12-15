<?php

namespace Tests\Unit;

use App\Services\TimezoneService;
use Tests\TestCase;

class TimezoneServiceTest extends TestCase
{
    public function test_converts_user_local_datetime_to_utc_and_back(): void
    {
        $service = new TimezoneService();

        $utc = $service->toUtc('2026-12-15 18:30:00', 'Asia/Yekaterinburg');

        $this->assertSame('UTC', $utc->timezoneName);
        $this->assertSame('2026-12-15 13:30:00', $utc->format('Y-m-d H:i:s'));

        $formatted = $service->formatForUser($utc, 'Asia/Yekaterinburg');
        $this->assertSame('15.12.2026 18:30', $formatted);

        $input = $service->formatForInput($utc, 'Europe/Moscow');
        $this->assertSame('2026-12-15T16:30', $input);
    }

    public function test_returns_supported_timezones_list(): void
    {
        $service = new TimezoneService();
        $zones = $service->supportedTimezones();

        $this->assertArrayHasKey('Asia/Yekaterinburg', $zones);
        $this->assertArrayHasKey('Europe/Moscow', $zones);
        $this->assertArrayHasKey('UTC', $zones);
    }
}
