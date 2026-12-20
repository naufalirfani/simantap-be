<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

class KotakTalentaCutoffService
{
    private const FILE_PATH = 'settings/kotak_talenta_cutoff.json';

    public static function getSettings(): array
    {
        $default = [
            'is_active' => false,
            'cutoff_date' => null,
            'keterangan' => '',
            'updated_at' => null,
        ];

        try {
            if (Storage::disk('local')->exists(self::FILE_PATH)) {
                $decoded = json_decode(Storage::disk('local')->get(self::FILE_PATH), true);
                if (is_array($decoded)) {
                    return array_merge($default, $decoded);
                }
            }
        } catch (\Throwable $e) {
            // fallback to default
        }

        return $default;
    }

    public static function saveSettings(array $data): array
    {
        $payload = [
            'is_active' => (bool) ($data['is_active'] ?? false),
            'cutoff_date' => !empty($data['cutoff_date']) ? (string) $data['cutoff_date'] : null,
            'keterangan' => trim((string) ($data['keterangan'] ?? '')),
            'updated_at' => now('Asia/Jakarta')->toIso8601String(),
        ];

        Storage::disk('local')->put(
            self::FILE_PATH,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );

        return self::getStatus();
    }

    public static function isCutoffPassed(): bool
    {
        $settings = self::getSettings();
        if (empty($settings['is_active']) || empty($settings['cutoff_date'])) {
            return false;
        }

        try {
            $deadline = Carbon::parse($settings['cutoff_date'], 'Asia/Jakarta')->endOfDay();
            return now('Asia/Jakarta')->gt($deadline);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function getStatus(): array
    {
        $settings = self::getSettings();
        $isActive = !empty($settings['is_active']) && !empty($settings['cutoff_date']);
        $isPassed = false;
        $daysRemaining = null;
        $secondsRemaining = null;

        if ($isActive) {
            try {
                $now = now('Asia/Jakarta');
                $deadline = Carbon::parse($settings['cutoff_date'], 'Asia/Jakarta')->endOfDay();
                $isPassed = $now->gt($deadline);
                $daysRemaining = (int) $now->copy()->startOfDay()->diffInDays(
                    Carbon::parse($settings['cutoff_date'], 'Asia/Jakarta')->startOfDay(),
                    false
                );
                $secondsRemaining = max(0, $now->diffInSeconds($deadline, false));
            } catch (\Throwable $e) {
                $isActive = false;
            }
        }

        return [
            'is_active' => $isActive,
            'cutoff_date' => $settings['cutoff_date'],
            'keterangan' => $settings['keterangan'] ?? '',
            'is_passed' => $isPassed,
            'days_remaining' => $daysRemaining,
            'seconds_remaining' => $secondsRemaining,
            'updated_at' => $settings['updated_at'] ?? null,
        ];
    }
}
