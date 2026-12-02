<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Optional contract for modules that let PNLCS render their configuration.
 *
 * The module declares data only. PNLCS owns rendering, validation, storage,
 * masking and encryption. A module that does not implement this contract keeps
 * the historical form and the legacy credential map.
 */
interface ModuleConfigProviderInterface
{
    /**
     * Declarative configuration for one scope.
     *
     * Supported scopes: server, product, gateway, registrar, ssl, addon,
     * service, global. A module answers for the scopes its type supports and
     * returns an empty list for the others.
     *
     * Field shape:
     * [
     *   'name' => 'limits.quota_bytes',   // dot notation, stored nested
     *   'label' => 'module::field.label', // translation key or plain text
     *   'type' => 'bytes',                // see ModuleConfigSchema::TYPES
     *   'default' => null,
     *   'required' => true,
     *   'rules' => ['min:0'],
     *   'options' => ['a' => 'A'],
     *   'options_source' => 'listPlans',  // module method returning [value => label]
     *   'visible_if' => ['field' => 'mode', 'equals' => 'live'],
     *   'description' => '...',
     *   'group' => 'connection',
     *   'order' => 10,
     *   'read_only' => false,
     * ]
     *
     * @return list<array<string, mixed>>
     */
    public function configSchema(string $scope): array;

    /**
     * Credentials required by the module.
     *
     * Secrets are never declared in an ordinary config schema. Each field maps
     * a logical key to an encrypted server column or to the platform store.
     *
     * @return array{
     *     kind: string,
     *     required: bool,
     *     fields?: list<array{key: string, label?: string, column?: string, store?: bool, required?: bool}>,
     *     label?: string
     * }
     */
    public function credentialRequirement(): array;
}
