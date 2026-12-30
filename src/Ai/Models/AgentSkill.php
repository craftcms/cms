<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ai\Models;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/**
 * A skill for the AI assistant: instructions for a kind of task, which the assistant follows when a task matches its
 * description, or the user chooses it with `/`. Skills apply to the whole site.
 *
 * @property int $id
 * @property string $title Unique.
 * @property string $body
 * @property string $description What the skill does and when to use it, which the assistant chooses skills by.
 *
 * @since 6.0.0
 */
class AgentSkill extends BaseModel
{
    use HasUid;

    #[\Override]
    protected $table = Table::AGENT_SKILLS;

    #[\Override]
    protected function casts(): array
    {
        return [
            'dateCreated' => 'immutable_datetime',
            'dateUpdated' => 'immutable_datetime',
        ];
    }

    /**
     * The name the assistant’s model knows the skill by. Titles can differ only in case or punctuation, which a slug
     * loses, so it ends with the ID.
     */
    public function name(): string
    {
        $slug = Str::slug(Str::ascii($this->title)) ?: 'skill';

        // Agent Skills names can’t have two hyphens in a row, which cutting the slug after one would leave.
        return rtrim(Str::limit($slug, 50, ''), '-')."-{$this->id}";
    }

    /**
     * The skill’s `SKILL.md` URI, which MCP clients that support skills read it by.
     */
    public function uri(): string
    {
        return "skill://{$this->name()}/SKILL.md";
    }

    /**
     * The skill as an Agent Skills `SKILL.md` file, with its name and description as frontmatter.
     */
    public function markdown(): string
    {
        return "---\n".Yaml::dump($this->frontmatter())."---\n\n$this->body\n";
    }

    /**
     * @return array{name: string, description: string}
     */
    public function frontmatter(): array
    {
        return ['name' => $this->name(), 'description' => $this->description];
    }
}
