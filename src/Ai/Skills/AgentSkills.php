<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ai\Skills;

use CraftCms\Cms\Ai\Models\AgentSkill;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds and saves the AI assistant’s skills, which apply to the whole site.
 *
 * @since 6.0.0
 */
readonly class AgentSkills
{
    /**
     * Returns all skills, by title.
     *
     * @return Collection<int, AgentSkill>
     */
    public function all(): Collection
    {
        return AgentSkill::query()
            ->orderBy('title')
            ->orderBy('id')
            ->get();
    }

    /**
     * Returns a skill by its ID.
     */
    public function find(int $id): ?AgentSkill
    {
        return AgentSkill::query()->find($id);
    }

    /**
     * Returns a skill by its `SKILL.md` URI, as {@see AgentSkill::uri()} returns it.
     */
    public function findByUri(string $uri): ?AgentSkill
    {
        if (! preg_match('#^skill://[^/]*-(\d+)/SKILL\.md$#', $uri, $matches)) {
            return null;
        }

        $skill = $this->find((int) $matches[1]);

        // A URI with an old title isn’t the skill’s anymore.
        return $skill?->uri() === $uri ? $skill : null;
    }

    /**
     * Saves a skill.
     */
    public function save(AgentSkill $skill): void
    {
        $skill->save();
    }
}
