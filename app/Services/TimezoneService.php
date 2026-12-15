<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeZone;

class TimezoneService
{
    /**
     * Список популярных часовых поясов РФ и мира.
     *
     * @return array<string, string>
     */
    public function supportedTimezones(): array
    {
        $zones = [
            'Europe/Kaliningrad' => 'Калининград',
            'Europe/Moscow' => 'Москва',
            'Europe/Samara' => 'Самара',
            'Asia/Yekaterinburg' => 'Екатеринбург',
            'Asia/Omsk' => 'Омск',
            'Asia/Novosibirsk' => 'Новосибирск',
            'Asia/Krasnoyarsk' => 'Красноярск',
            'Asia/Irkutsk' => 'Иркутск',
            'Asia/Yakutsk' => 'Якутск',
            'Asia/Vladivostok' => 'Владивосток',
            'Asia/Magadan' => 'Магадан',
            'Asia/Kamchatka' => 'Камчатка',
            'UTC' => 'UTC (Всемирное время)',
            'Europe/Minsk' => 'Минск',
            'Asia/Almaty' => 'Алматы',
            'Asia/Tashkent' => 'Ташкент',
            'Europe/London' => 'Лондон',
            'Europe/Berlin' => 'Берлин',
            'America/New_York' => 'Нью-Йорк',
            'Asia/Tokyo' => 'Токио',
        ];

        $result = [];
        foreach ($zones as $tz => $label) {
            $result[$tz] = sprintf('%s (%s)', $label, $this->offsetLabel($tz));
        }

        return $result;
    }

    /**
     * Конвертирует локальные дату/время пользователя в UTC для хранения в БД.
     */
    public function toUtc(CarbonInterface|string $localDateTime, string $userTimezone): Carbon
    {
        $tz = $this->normalizeTimezone($userTimezone);

        if ($localDateTime instanceof CarbonInterface) {
            return Carbon::instance($localDateTime->toDateTime())->setTimezone('UTC');
        }

        return Carbon::parse($localDateTime, $tz)->setTimezone('UTC');
    }

    /**
     * Конвертирует UTC дату/время из БД в часовой пояс пользователя.
     */
    public function toUserTimezone(CarbonInterface|string $utcDateTime, string $userTimezone): Carbon
    {
        $tz = $this->normalizeTimezone($userTimezone);

        if ($utcDateTime instanceof CarbonInterface) {
            return Carbon::instance($utcDateTime->toDateTime())->setTimezone($tz);
        }

        return Carbon::parse($utcDateTime, 'UTC')->setTimezone($tz);
    }

    /**
     * Форматирует дату/время в часовом поясе пользователя.
     */
    public function formatForUser(
        CarbonInterface|string|null $utcDateTime,
        string $userTimezone,
        string $format = 'd.m.Y H:i'
    ): string {
        if ($utcDateTime === null || $utcDateTime === '') {
            return '—';
        }

        return $this->toUserTimezone($utcDateTime, $userTimezone)->format($format);
    }

    /**
     * Форматирует дату/время для HTML input[type="datetime-local"].
     */
    public function formatForInput(CarbonInterface|string|null $utcDateTime, string $userTimezone): string
    {
        if ($utcDateTime === null || $utcDateTime === '') {
            return '';
        }

        return $this->toUserTimezone($utcDateTime, $userTimezone)->format('Y-m-d\TH:i');
    }

    /**
     * Возвращает смещение в формате UTC+5 / UTC-4 / UTC+0.
     */
    public function offsetLabel(string $timezone): string
    {
        $tz = $this->normalizeTimezone($timezone);
        $offsetSeconds = Carbon::now($tz)->utcOffset() * 60;
        $hours = intdiv($offsetSeconds, 3600);
        $minutes = abs(intdiv($offsetSeconds % 3600, 60));

        if ($minutes > 0) {
            return sprintf('UTC%+d:%02d', $hours, $minutes);
        }

        return sprintf('UTC%+d', $hours);
    }

    private function normalizeTimezone(string $timezone): string
    {
        if (in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            return $timezone;
        }

        return 'Asia/Yekaterinburg';
    }
}
