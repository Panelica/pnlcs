<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Product;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Optional product-form slot for a server module.
 *
 * Some modules sell a configuration that is not a flat list of fields: a
 * cluster image picker, a plan and app template read from the panel, a grid of
 * resources with presets. Such a module returns its own panel (a view inside
 * the module folder) and owns validation and saving, so the core keeps no
 * module-specific branch.
 */
interface ModuleProductPanelInterface
{
    public function productPanel(Product $product): ?Htmlable;

    /**
     * Whether this panel belongs to the given server type.
     *
     * A panel is not always tied to exactly one type: the Panelica resource
     * card is also shown for products without a module and for Custom.
     */
    public function productPanelAppliesTo(string $serverType): bool;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string> field => error message
     */
    public function validateProductPanel(array $input, ?Product $product = null): array;

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveProductPanel(Product $product, array $input): void;
}
