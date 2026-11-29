<?php

namespace App\Support\Addons;

final readonly class AddonInstruction
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public int $executionId,
        public int $serviceAddonId,
        public string $operation,
        public string $parameter,
        public mixed $value,
        public ?string $unit,
        public array $options,
        public string $configurationHash,
        public ?int $appliedExecutionId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'execution_id' => $this->executionId,
            'service_addon_id' => $this->serviceAddonId,
            'operation' => $this->operation,
            'parameter' => $this->parameter,
            'value' => $this->value,
            'unit' => $this->unit,
            'options' => $this->options,
            'configuration_hash' => $this->configurationHash,
            'applied_execution_id' => $this->appliedExecutionId,
        ];
    }
}
