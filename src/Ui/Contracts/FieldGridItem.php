<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Contracts;

/**
 * Marks a node that lays out in rows with fields, on the field grid.
 *
 * Consecutive grid items share a field group, where they can sit side by side.
 * Other nodes render as full-width blocks between those groups.
 *
 * @since 6.0.0
 */
interface FieldGridItem extends Node {}
