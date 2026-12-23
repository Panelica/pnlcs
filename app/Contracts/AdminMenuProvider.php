<?php

namespace App\Contracts;

/**
 * Optional capability for an addon that publishes admin navigation links.
 *
 * An addon implementing this contract is represented only by adminMenu() in
 * the admin navigation. sidebar() is the legacy fallback for addons that do
 * not implement this contract and is shown in Extensions.
 *
 * Entries are published into one of the existing menu locations. They are
 * collected by AdminMenuRegistry, which filters inactive addons, permissions
 * and routes, then renders the location slot in the layout.
 *
 * An entry with `sidebar => true` also gets a section of its own at the top of
 * the admin sidebar while one of its pages is open: the label is the heading,
 * `icon` (a Font Awesome name such as `fa-truck`) sits beside it, and the
 * children are the links. A page is one of its pages when its address is the
 * entry's or a child's, or lies under one of them. A child may carry `badge`,
 * a whole number shown beside the link when above zero, and `badge_style`
 * (`warning` or `info`). adminMenu() runs on every admin page, so a count must
 * be cheap to read.
 */
interface AdminMenuProvider
{
    /**
     * @return array<int, array{
     *     location: string,
     *     label: string,
     *     route?: string,
     *     parameters?: array<string, mixed>,
     *     url?: string,
     *     permission?: string|null,
     *     order?: int,
     *     sidebar?: bool,
     *     icon?: string,
     *     children?: array<int, array{
     *         label: string,
     *         route?: string,
     *         parameters?: array<string, mixed>,
     *         url?: string,
     *         permission?: string|null,
     *         badge?: int,
     *         badge_style?: string
     *     }>
     * }>
     */
    public function adminMenu(): array;
}
