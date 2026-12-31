<?php

namespace Modules\Ksef;

use App\Models\AddonSetting;
use Modules\Ksef\Support\Nip;

/**
 * Resolves the KSeF addon's effective configuration: built-in defaults from
 * config/ksef.php overlaid with operator values stored in the generic addon
 * settings store (addon = "ksef").
 *
 * NIP is shared across environments. Certificate credentials are stored per
 * environment so integration/test and production keys never overwrite one
 * another.
 */
final class KsefSettings
{
    public const ENVIRONMENTS = ['integration', 'demo', 'prod'];

    public const SEND_MODES = ['all', 'business', 'never'];

    /**
     * Config fields declared by the addon, rendered and saved by the addon
     * skeleton (AddonController / addon-output view).
     *
     * @return array<int, array{name: string, label: string, type: string, default?: mixed, hint?: string}>
     */
    public static function fields(): array
    {
        $d = config('ksef');
        $environmentLabels = self::environmentLabels();

        $fields = [
            ['name' => 'nip', 'label' => __('messages.ksef.nip'), 'type' => 'text', 'hint' => __('messages.ksef.nip_hint')],
            ['name' => 'environment', 'label' => __('messages.ksef.environment'), 'type' => 'select', 'options' => $environmentLabels, 'default' => $d['environment']],
            ['name' => 'send_mode', 'label' => __('messages.ksef.send_mode'), 'type' => 'select', 'options' => self::sendModeLabels(), 'default' => $d['send_mode'] ?? 'all', 'hint' => __('messages.ksef.send_mode_hint')],
        ];

        foreach (self::ENVIRONMENTS as $environment) {
            $label = $environmentLabels[$environment];

            $fields[] = [
                'name' => $environment.'_private_key',
                'label' => __('messages.ksef.private_key_for', ['environment' => $label]),
                'type' => 'textarea',
                'secret' => true,
                'group' => $label,
                'hint' => __('messages.ksef.private_key_hint'),
            ];
            $fields[] = [
                'name' => $environment.'_private_key_passphrase',
                'label' => __('messages.ksef.private_key_passphrase_for', ['environment' => $label]),
                'type' => 'password',
                'group' => $label,
                'hint' => __('messages.ksef.private_key_passphrase_hint'),
            ];
            $fields[] = [
                'name' => $environment.'_certificate',
                'label' => __('messages.ksef.certificate_for', ['environment' => $label]),
                'type' => 'textarea',
                'group' => $label,
                'hint' => __('messages.ksef.certificate_hint'),
            ];
        }

        $fields[] = ['name' => 'connect_timeout', 'label' => __('messages.ksef.connect_timeout'), 'type' => 'text', 'default' => $d['http']['connect_timeout']];
        $fields[] = ['name' => 'request_timeout', 'label' => __('messages.ksef.request_timeout'), 'type' => 'text', 'default' => $d['http']['request_timeout']];

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public static function resolve(): array
    {
        $defaults = config('ksef');
        $stored = AddonSetting::getForAddon('ksef');
        $environment = self::environment($stored, (string) $defaults['environment']);
        $credentials = self::credentials($stored, $environment, $defaults);

        return [
            'nip' => Nip::normalize(self::pick($stored, 'nip', $defaults['nip'])),
            'environment' => $environment,
            'send_mode' => self::sendMode($stored, (string) ($defaults['send_mode'] ?? 'all')),
            'private_key' => $credentials['private_key'],
            'private_key_passphrase' => $credentials['private_key_passphrase'],
            'certificate' => $credentials['certificate'],
            'endpoint' => self::endpoint($environment),
            'http' => [
                'connect_timeout' => (int) self::pick($stored, 'connect_timeout', $defaults['http']['connect_timeout']),
                'request_timeout' => (int) self::pick($stored, 'request_timeout', $defaults['http']['request_timeout']),
            ],
        ];
    }

    /**
     * Whether the addon has enough configuration to talk to KSeF.
     */
    public static function configured(): bool
    {
        $s = self::resolve();

        return Nip::isValid($s['nip']) && filled($s['private_key']) && filled($s['certificate']);
    }

    /**
     * Setting keys holding the credentials of one environment.
     *
     * @return array{private_key: string, private_key_passphrase: string, certificate: string}
     */
    public static function credentialKeys(string $environment): array
    {
        return [
            'private_key' => $environment.'_private_key',
            'private_key_passphrase' => $environment.'_private_key_passphrase',
            'certificate' => $environment.'_certificate',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function sendModeLabels(): array
    {
        return [
            'all' => __('messages.ksef.send_mode_all'),
            'business' => __('messages.ksef.send_mode_business'),
            'never' => __('messages.ksef.send_mode_never'),
        ];
    }

    private static function sendMode(array $stored, string $default): string
    {
        $mode = (string) self::pick($stored, 'send_mode', $default);

        if (in_array($mode, self::SEND_MODES, true)) {
            return $mode;
        }

        // Fall back to sending everything, the behaviour of every release
        // before this setting: a stored value we cannot read must not quietly
        // narrow what a shop submits.
        return in_array($default, self::SEND_MODES, true) ? $default : 'all';
    }

    /**
     * @return array<string, string>
     */
    public static function environmentLabels(): array
    {
        return [
            'integration' => __('messages.ksef.environment_integration'),
            'demo' => __('messages.ksef.environment_demo'),
            'prod' => __('messages.ksef.environment_prod'),
        ];
    }

    private static function environment(array $stored, string $default): string
    {
        $environment = (string) self::pick($stored, 'environment', $default);

        return in_array($environment, self::ENVIRONMENTS, true) ? $environment : $default;
    }

    /**
     * @return array{private_key: mixed, private_key_passphrase: mixed, certificate: mixed}
     */
    private static function credentials(array $stored, string $environment, array $defaults): array
    {
        $keys = self::credentialKeys($environment);
        $credentials = [
            'private_key' => self::pick($stored, $keys['private_key'], null),
            'private_key_passphrase' => self::pick($stored, $keys['private_key_passphrase'], null),
            'certificate' => self::pick($stored, $keys['certificate'], null),
        ];

        if ($credentials['private_key'] !== null || $credentials['private_key_passphrase'] !== null || $credentials['certificate'] !== null) {
            return $credentials;
        }

        // Backward compatibility: older installs stored one credential set
        // under the legacy global keys. Fall back to it whenever the selected
        // environment has no credentials of its own, even when another
        // environment has already been given per-environment credentials.
        return [
            'private_key' => self::pick($stored, 'private_key', $defaults['private_key']),
            'private_key_passphrase' => self::pick($stored, 'private_key_passphrase', $defaults['private_key_passphrase']),
            'certificate' => self::pick($stored, 'certificate', $defaults['certificate']),
        ];
    }

    private static function endpoint(string $environment): string
    {
        return config('ksef.endpoints.'.$environment, config('ksef.endpoints.demo'));
    }

    private static function pick(array $stored, string $key, mixed $default): mixed
    {
        return array_key_exists($key, $stored) && $stored[$key] !== null && $stored[$key] !== ''
            ? $stored[$key]
            : $default;
    }
}
