<?php

namespace App\Contracts;

/**
 * @deprecated since 1.37: declare a ServerFormProfile on ModuleManifestInterface
 *             instead. This interface stays as an adapter in 1.x and is removed
 *             in 2.0.
 *
 * Optional hints for the standard server form.
 *
 * A module declares which standard fields its server type uses. The platform
 * hides the rest for that type, so a module that authenticates with a single
 * API key does not show username, access hash or nameserver fields that have
 * no meaning for it.
 *
 * Keys:
 * - username (bool): show the username field
 * - access_hash (bool): show the access-hash/API-secret field
 * - nameservers (bool): show the nameserver fields
 * - username_label (string): label for the username field
 * - username_placeholder (string): placeholder for that field
 * - hash_label (string): label for the access-hash/API-secret field
 * - hash_placeholder (string): placeholder for that field
 * - password_label (string): label for the password/API-key field
 * - password_placeholder (string): placeholder for that field
 * - hint (string): short help text rendered under the module card
 * - port (int|null): default port for the type
 */
interface ModuleServerFormInterface
{
    /**
     * @return array{
     *     username?: bool,
     *     access_hash?: bool,
     *     nameservers?: bool,
     *     username_label?: string,
     *     username_placeholder?: string,
     *     hash_label?: string,
     *     hash_placeholder?: string,
     *     password_label?: string,
     *     password_placeholder?: string,
     *     hint?: string,
     *     port?: int|null
     * }
     */
    public function serverFormProfile(): array;
}
