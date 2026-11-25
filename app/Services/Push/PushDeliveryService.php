<?php

namespace App\Services\Push;

use App\Models\DevicePushToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Routes each device to the provider that can wake it:
 * Expo (ExponentPushToken) → exp.host;
 * native iOS hex → APNs;
 * Android / FCM tokens → Firebase (when configured).
 */
class PushDeliveryService
{
    public function __construct(
        private readonly ApnsPushService $apns,
        private readonly FcmPushService $fcm,
        private readonly ExpoPushService $expo
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function sendToUser(User $user, string $title, string $body, array $data = []): void
    {
        if (! $this->pushesEnabled()) {
            return;
        }

        $tokens = $this->tokensForSingleDelivery($user);
        if ($tokens->isEmpty()) {
            return;
        }

        $expo = [];
        $apns = [];
        $other = [];
        foreach ($tokens as $row) {
            if (! $row instanceof DevicePushToken || ! is_string($row->token) || $row->token === '') {
                continue;
            }
            if (ExpoPushService::isExpoToken($row->token)) {
                $expo[] = $row->token;
            } elseif ($this->isNativeApnsToken($row)) {
                $apns[] = $row->token;
            } else {
                $other[] = $row->token;
            }
        }

        if ($expo !== [] && $this->expo->isEnabled()) {
            $this->expo->sendToTokens($expo, $title, $body, $data);

            // Expo apps (ExponentPushToken) already receive via exp.host — skip parallel FCM/APNs for the same alert.
            return;
        }

        if ($apns !== []) {
            $this->apns->sendToTokens($apns, $title, $body, $data);
        }

        if ($other !== [] && $this->fcm->isEnabled()) {
            $this->fcm->sendToTokens($other, $title, $body, $data);
        }
    }

    /**
     * @return Collection<int, DevicePushToken>
     */
    private function tokensForSingleDelivery(User $user): Collection
    {
        $rows = DevicePushToken::query()
            ->where('user_id', $user->id)
            ->get()
            ->sort(function (DevicePushToken $a, DevicePushToken $b) {
                $ta = $a->last_used_at ?? $a->created_at;
                $tb = $b->last_used_at ?? $b->created_at;
                if ($ta != $tb) {
                    return $tb <=> $ta;
                }
                $aExpo = ExpoPushService::isExpoToken((string) $a->token);
                $bExpo = ExpoPushService::isExpoToken((string) $b->token);
                if ($aExpo !== $bExpo) {
                    return $aExpo ? -1 : 1;
                }

                return $b->id <=> $a->id;
            })
            ->values();

        if ($rows->count() <= 1) {
            return $rows;
        }

        $picked = collect();
        $seenDevices = [];
        $seenOrphanPlatform = [];

        foreach ($rows as $row) {
            $deviceId = is_string($row->device_id) ? trim($row->device_id) : '';
            if ($deviceId !== '') {
                if (isset($seenDevices[$deviceId])) {
                    continue;
                }
                $seenDevices[$deviceId] = true;
                $picked->push($row);

                continue;
            }

            $platform = strtolower((string) ($row->platform ?: 'unknown'));
            if (isset($seenOrphanPlatform[$platform])) {
                continue;
            }
            $seenOrphanPlatform[$platform] = true;
            $picked->push($row);
        }

        return $picked->values();
    }

    private function pushesEnabled(): bool
    {
        try {
            return Setting::get('push_notifications_enabled', '1') === '1';
        } catch (\Throwable) {
            return true;
        }
    }

    private function isNativeApnsToken(DevicePushToken $row): bool
    {
        if (ExpoPushService::isExpoToken($row->token)) {
            return false;
        }

        $platform = strtolower((string) $row->platform);
        if (in_array($platform, ['android', 'web'], true)) {
            return false;
        }

        $hex = strtolower(str_replace([' ', '<', '>', '-'], '', $row->token));

        return (bool) preg_match('/^[a-f0-9]{64}$/', $hex);
    }
}