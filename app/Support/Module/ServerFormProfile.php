<?php

declare(strict_types=1);

namespace App\Support\Module;

/**
 * Which standard server-form fields a module type uses.
 *
 * A typed view of the array `ModuleServerFormInterface::serverFormProfile()`
 * returns. Every property is nullable on purpose: null means "not declared",
 * so merging a profile over the form's defaults keeps the default instead of
 * turning a missing key into `false`.
 */
final class ServerFormProfile
{
    public function __construct(
        public readonly ?bool $username = null,
        public readonly ?bool $accessHash = null,
        public readonly ?bool $nameservers = null,
        public readonly ?string $usernameLabel = null,
        public readonly ?string $usernamePlaceholder = null,
        public readonly ?string $hashLabel = null,
        public readonly ?string $hashPlaceholder = null,
        public readonly ?string $passwordLabel = null,
        public readonly ?string $passwordPlaceholder = null,
        public readonly ?string $hint = null,
        public readonly ?int $port = null,
    ) {}

    /**
     * @param  array<string, mixed>  $profile
     */
    public static function fromArray(array $profile): self
    {
        return new self(
            username: array_key_exists('username', $profile) ? (bool) $profile['username'] : null,
            accessHash: array_key_exists('access_hash', $profile) ? (bool) $profile['access_hash'] : null,
            nameservers: array_key_exists('nameservers', $profile) ? (bool) $profile['nameservers'] : null,
            usernameLabel: isset($profile['username_label']) ? (string) $profile['username_label'] : null,
            usernamePlaceholder: isset($profile['username_placeholder']) ? (string) $profile['username_placeholder'] : null,
            hashLabel: isset($profile['hash_label']) ? (string) $profile['hash_label'] : null,
            hashPlaceholder: isset($profile['hash_placeholder']) ? (string) $profile['hash_placeholder'] : null,
            passwordLabel: isset($profile['password_label']) ? (string) $profile['password_label'] : null,
            passwordPlaceholder: isset($profile['password_placeholder']) ? (string) $profile['password_placeholder'] : null,
            hint: isset($profile['hint']) ? (string) $profile['hint'] : null,
            port: array_key_exists('port', $profile) && $profile['port'] !== null ? (int) $profile['port'] : null,
        );
    }

    /**
     * The declared keys only, in the shape the legacy interface returns, so a
     * manifest and a legacy module are observationally equal.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $profile = [];

        if ($this->username !== null) {
            $profile['username'] = $this->username;
        }
        if ($this->accessHash !== null) {
            $profile['access_hash'] = $this->accessHash;
        }
        if ($this->nameservers !== null) {
            $profile['nameservers'] = $this->nameservers;
        }
        if ($this->usernameLabel !== null) {
            $profile['username_label'] = $this->usernameLabel;
        }
        if ($this->usernamePlaceholder !== null) {
            $profile['username_placeholder'] = $this->usernamePlaceholder;
        }
        if ($this->hashLabel !== null) {
            $profile['hash_label'] = $this->hashLabel;
        }
        if ($this->hashPlaceholder !== null) {
            $profile['hash_placeholder'] = $this->hashPlaceholder;
        }
        if ($this->passwordLabel !== null) {
            $profile['password_label'] = $this->passwordLabel;
        }
        if ($this->passwordPlaceholder !== null) {
            $profile['password_placeholder'] = $this->passwordPlaceholder;
        }
        if ($this->hint !== null) {
            $profile['hint'] = $this->hint;
        }
        if ($this->port !== null) {
            $profile['port'] = $this->port;
        }

        return $profile;
    }
}
