<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ai\Assistant;

use Generator;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Streaming\Protocols\AgentUserInteractionProtocol;

/**
 * Streams the AI assistant’s turns as AG-UI events, as `laravel/ai` does, with the results of the assistant’s own
 * display tools expanded for the chat: the model gets a compact result, and the chat what it shows.
 *
 * @internal
 *
 * @since 6.0.0
 */
class AssistantStreamProtocol extends AgentUserInteractionProtocol
{
    /**
     * Whether the turn streamed to its end, with or without an error.
     */
    private bool $streamed = false;

    /**
     * Logs a turn that the request ended before it finished, such as when a proxy’s timeout closed the connection. PHP
     * stops the request silently then, and the chat can only say that the reply was cut off.
     */
    #[\Override]
    protected function parts(StreamableAgentResponse $response): Generator
    {
        $this->streamed = false;

        // A long-running worker, such as Octane’s, never shuts down after a request, so it would pile these up.
        if (! isset($_SERVER['LARAVEL_OCTANE'])) {
            register_shutdown_function(function (): void {
                if (! $this->streamed) {
                    Log::warning('The AI assistant’s reply was cut off before it finished.', [
                        'threadId' => $this->threadId,
                        'connectionAborted' => connection_aborted() === 1,
                    ]);
                }
            });
        }

        try {
            yield from parent::parts($response);
        } finally {
            // Not run when the request ends partway through, as PHP doesn’t unwind the stream then.
            $this->streamed = true;
        }
    }

    /**
     * Marks the results of tool calls that failed as errors, which TanStack AI’s client reads from `state`, as
     * {@see Transcript} does when the conversation is shown again.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    protected function toolResultPart(ToolResult $event): array
    {
        $part = parent::toolResultPart($event);

        return ! $event->successful && ! $event->denied ? [...$part, 'state' => 'output-error'] : $part;
    }

    #[\Override]
    protected function toolResultContent(ToolResult $event): string
    {
        $content = parent::toolResultContent($event);

        return $event->successful ? ToolDisplays::forDisplay($event->toolResult->name, $content) : $content;
    }
}
