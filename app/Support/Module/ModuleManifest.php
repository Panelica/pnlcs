<?php

declare(strict_types=1);

namespace App\Support\Module;

use App\Contracts\UsageProvider;

/**
 * Everything a module declares, in one typed value.
 *
 * Data only: it can be built, compared and cached without calling a module's
 * I/O. The settings schema is a reference, not the schema itself; producing it
 * stays the module's business.
 *
 * `clientPanelPort` is where a customer signs in to the panel, for a panel
 * that answers customers on another port than its API (cPanel: 2083 beside
 * WHM's 2087). Null means the server's own port is the one to give out.
 */
final class ModuleManifest
{
    /**
     * @param  list<string>  $optionSources  methods usable as `options_source`
     */
    public function __construct(
        public readonly ?ServerFormProfile $serverForm = null,
        public readonly array $optionSources = [],
        public readonly ?UsageProvider $usage = null,
        public readonly ?string $settingsSchema = null,
        public readonly ?int $clientPanelPort = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->serverForm === null
            && $this->optionSources === []
            && $this->usage === null
            && $this->settingsSchema === null
            && $this->clientPanelPort === null;
    }

    /**
     * A copy with the given members, keeping what was not supplied.
     *
     * @param  list<string>|null  $optionSources
     */
    public function with(
        ?ServerFormProfile $serverForm = null,
        ?array $optionSources = null,
        ?UsageProvider $usage = null,
        ?string $settingsSchema = null,
        ?int $clientPanelPort = null,
    ): self {
        return new self(
            serverForm: $serverForm ?? $this->serverForm,
            optionSources: $optionSources ?? $this->optionSources,
            usage: $usage ?? $this->usage,
            settingsSchema: $settingsSchema ?? $this->settingsSchema,
            clientPanelPort: $clientPanelPort ?? $this->clientPanelPort,
        );
    }
}
