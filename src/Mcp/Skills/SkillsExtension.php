<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Skills;

use CraftCms\Cms\Ai\Models\AgentSkill;
use CraftCms\Cms\Ai\Skills\AgentSkills;
use Mcp\Schema\Extension\ExtensionIdentifier;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Server\Extension\ServerExtensionInterface;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;

/**
 * Serves the AI assistant’s skills through MCP’s official skills extension, so clients that support it list them up
 * front and load them like local skills. Each skill is one `SKILL.md` file, which the `skill://{name}/SKILL.md`
 * resource template returns.
 *
 * @see https://modelcontextprotocol.io/extensions/skills/overview
 *
 * @implements RequestHandlerInterface<SkillsResult>
 *
 * @since 6.0.0
 */
readonly class SkillsExtension implements RequestHandlerInterface, ServerExtensionInterface
{
    public const string Id = 'io.modelcontextprotocol/skills';

    public function __construct(private AgentSkills $skills) {}

    public function getId(): ExtensionIdentifier
    {
        return new ExtensionIdentifier(self::Id);
    }

    /** No `directoryRead`, as each skill is one file. */
    public function getCapabilities(): array
    {
        return [];
    }

    public function getMessages(): array
    {
        return [ListSkillsRequest::class, GetSkillRequest::class];
    }

    public function getRequestHandlers(): iterable
    {
        return [$this];
    }

    public function supports(Request $request): bool
    {
        return $request instanceof ListSkillsRequest || $request instanceof GetSkillRequest;
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        if ($request instanceof GetSkillRequest) {
            $skill = $this->skills->findByUri($request->uri);

            if (! $skill) {
                return Error::forInvalidParams("No skill is served at $request->uri", $request->getId());
            }

            return new Response($request->getId(), new SkillsResult(['skill' => $this->entry($skill)]));
        }

        return new Response($request->getId(), new SkillsResult([
            'skills' => $this->skills->all()->map($this->entry(...))->values()->all(),
        ]));
    }

    /**
     * A skill entry, with its one file’s digest and size, which clients check the file against.
     *
     * @return array{uri: string, frontmatter: array{name: string, description: string}, resources: list<array{uri: string, digest: string, size: int}>}
     */
    private function entry(AgentSkill $skill): array
    {
        $markdown = $skill->markdown();

        return [
            'uri' => $skill->uri(),
            'frontmatter' => $skill->frontmatter(),
            'resources' => [[
                'uri' => $skill->uri(),
                'digest' => 'sha256:'.hash('sha256', $markdown),
                'size' => strlen($markdown),
            ]],
        ];
    }
}
