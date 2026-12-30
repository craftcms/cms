<?php

declare(strict_types=1);

namespace CraftCms\Cms\Component\Contracts;

/**
 * ProjectConfigCompatible is implemented by components whose settings can be
 * kept in project config, which travels between environments, so their
 * settings refer to other things by UID or handle rather than by ID.
 *
 * A component is told when its settings will be kept there, so it can offer
 * only what works in project config, such as a condition whose element rules
 * take IDs as text that can be set per environment.
 *
 * Only such widgets can be added to the dashboards admins set up in
 * Settings → Dashboard.
 *
 * @since 6.0.0
 */
interface ProjectConfigCompatible
{
    /**
     * Whether the component's settings will be kept in project config.
     */
    public bool $forProjectConfig { get; set; }
}
