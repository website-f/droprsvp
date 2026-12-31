<?php

namespace App\Services\Payments;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

/**
 * Airwallex credentials and switches — entered by the superadmin under
 * Settings → Airwallex, never in .env.
 *
 * Two complete sets are kept side by side, like test and live keys: one for
 * the SANDBOX (fake cards, no money) and one for PRODUCTION. A switch picks
 * which one checkout uses ("active"); the other stays saved, so moving from
 * testing to live — or back — is one click, not re-entering keys.
 *
 * Secrets (API key, webhook secret) are stored encrypted with APP_KEY and
 * never sent back to the browser; the form only learns whether one is saved
 * and its last four characters.
 *
 * Each order remembers the environment it was paid in (orders.meta), so a
 * refund, a payment check or a webhook for it always goes to that one, even
 * after the switch moves.
 */
final class Airwallex
{
    public const KEY = 'airwallex';

    public const ENVS = ['sandbox', 'production'];

    public const BASE = [
        // As in Airwallex's API introduction (sandbox and live are separate accounts).
        'sandbox' => 'https://api.sandbox.airwallex.com',
        'production' => 'https://api.airwallex.com',
    ];

    /** Checkout Sessions need this API version or later. */
    public const API_VERSION = '2026-08-21';

    private const FIELDS = ['client_id', 'account_id', 'api_key', 'webhook_secret', 'api_version'];

    /** The stored settings in the two-environment shape (older single-set data is read as its env's set). */
    private static function stored(): array
    {
        $s = Setting::getArray(self::KEY, []);
        $active = ($s['env'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox';

        $sets = [];
        foreach (self::ENVS as $env) {
            $sets[$env] = (array) ($s[$env] ?? []);
        }
        // Saved before there were two sets: those keys belong to the env they were saved for.
        if (! isset($s['sandbox']) && ! isset($s['production']) && isset($s['client_id'])) {
            $sets[$active] = array_intersect_key($s, array_flip(self::FIELDS));
        }

        return ['enabled' => (bool) ($s['enabled'] ?? false), 'env' => $active, 'sets' => $sets];
    }

    /** The environment checkout uses now. */
    public static function activeEnv(): string
    {
        return self::stored()['env'];
    }

    /**
     * One environment's settings (the active one when $env is null).
     *
     * @return array{enabled: bool, env: string, client_id: string, account_id: string, api_key: string, webhook_secret: string, api_version: string}
     */
    public static function config(?string $env = null): array
    {
        $s = self::stored();
        $env = in_array($env, self::ENVS, true) ? $env : $s['env'];
        $set = $s['sets'][$env];

        return [
            'enabled' => $s['enabled'],
            'env' => $env,
            'client_id' => (string) ($set['client_id'] ?? ''),
            'account_id' => (string) ($set['account_id'] ?? ''),
            'api_key' => self::decrypt($set['api_key'] ?? null),
            'webhook_secret' => self::decrypt($set['webhook_secret'] ?? null),
            'api_version' => (string) (($set['api_version'] ?? '') ?: self::API_VERSION),
        ];
    }

    /** Has this environment everything a payment needs? (Not whether it is switched on.) */
    public static function ready(?string $env = null): bool
    {
        $c = self::config($env);

        return $c['client_id'] !== '' && $c['api_key'] !== '' && $c['account_id'] !== '';
    }

    /** Switched on, and the active environment is complete. */
    public static function configured(): bool
    {
        return self::stored()['enabled'] && self::ready();
    }

    /**
     * Why events outside Malaysia can't take payments, in words for the admin —
     * null when they can.
     */
    public static function problem(): ?string
    {
        if (self::configured()) {
            return null;
        }

        $env = ucfirst(self::activeEnv());
        $c = self::config();
        $missing = array_keys(array_filter([
            'account ID' => $c['account_id'] === '',
            'client ID' => $c['client_id'] === '',
            'API key' => $c['api_key'] === '',
        ]));

        return implode(' ', array_filter([
            $missing ? $env.' is in use, but its '.collect($missing)->join(', ', ' and ').(count($missing) === 1 ? ' is' : ' are').' missing.' : null,
            self::stored()['enabled'] ? null : 'The Airwallex switch is off.',
        ]));
    }

    public static function baseUrl(?string $env = null): string
    {
        return self::BASE[self::config($env)['env']];
    }

    /**
     * Save from the admin form: the switches, and each environment's set.
     * A blank secret keeps the saved one (the form never receives it);
     * `clear_*` removes it.
     */
    public static function save(array $input): void
    {
        $old = self::stored();
        $out = [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'env' => ($input['env'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox',
        ];

        foreach (self::ENVS as $env) {
            $in = (array) ($input[$env] ?? []);
            $prev = $old['sets'][$env];
            $set = [
                'client_id' => trim((string) ($in['client_id'] ?? ($prev['client_id'] ?? ''))),
                'account_id' => trim((string) ($in['account_id'] ?? ($prev['account_id'] ?? ''))),
                'api_version' => trim((string) ($in['api_version'] ?? ($prev['api_version'] ?? ''))),
                'api_key' => $prev['api_key'] ?? null,
                'webhook_secret' => $prev['webhook_secret'] ?? null,
            ];
            foreach (['api_key', 'webhook_secret'] as $secret) {
                if (! empty($in['clear_'.$secret])) {
                    $set[$secret] = null;
                } elseif (filled($in[$secret] ?? null)) {
                    $set[$secret] = Crypt::encryptString(trim((string) $in[$secret]));
                }
            }
            $out[$env] = $set;
        }

        Setting::putArray(self::KEY, $out);
    }

    /** What the admin form may see: no secret ever leaves the server. */
    public static function forForm(): array
    {
        $s = self::stored();
        $sets = [];
        foreach (self::ENVS as $env) {
            $c = self::config($env);
            $sets[$env] = [
                'client_id' => $c['client_id'],
                'account_id' => $c['account_id'],
                'api_version' => (string) ($s['sets'][$env]['api_version'] ?? ''),
                'api_key_set' => $c['api_key'] !== '',
                'api_key_hint' => $c['api_key'] !== '' ? '••••'.substr($c['api_key'], -4) : null,
                'webhook_secret_set' => $c['webhook_secret'] !== '',
                'ready' => self::ready($env),
                'webhook_url' => self::webhookUrl($env),
            ];
        }

        return [
            'enabled' => $s['enabled'],
            'env' => $s['env'],
            'configured' => self::configured(),
            'problem' => self::problem(),
            'sandbox' => $sets['sandbox'],
            'production' => $sets['production'],
        ];
    }

    /** Where Airwallex sends this environment's webhooks — one address each. */
    public static function webhookUrl(string $env): string
    {
        return $env === 'sandbox' ? route('webhooks.airwallex.sandbox') : route('webhooks.airwallex');
    }

    private static function decrypt(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return ''; // APP_KEY changed: treat as not set rather than crash checkout
        }
    }
}
