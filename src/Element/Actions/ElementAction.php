<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Actions;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Concerns\ConfigurableComponent;
use CraftCms\Cms\Element\Contracts\ElementActionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
abstract class ElementAction extends Component implements ElementActionInterface
{
    use ConfigurableComponent;

    /**
     * @var class-string<ElementInterface>
     */
    protected string $elementType;

    private ?string $message = null;

    private ?Response $response = null;

    public static function isDestructive(): bool
    {
        return false;
    }

    public static function isDownload(): bool
    {
        return false;
    }

    public static function supportsBulk(): bool
    {
        return true;
    }

    /**
     * Element actions can be performed from a queue job, unless they're
     * downloads, which need the request to send their file back to.
     */
    public function supportsQueue(): bool
    {
        return ! static::isDownload();
    }

    public function setElementType(string $elementType): void
    {
        $this->elementType = $elementType;
    }

    /**
     * @deprecated in 6.0.0-beta.4. Only the legacy element index uses trigger IDs.
     */
    public function getTriggerId(): string
    {
        return sprintf('%s-actiontrigger', static::class);
    }

    public function getTriggerLabel(): string
    {
        return static::displayName();
    }

    /**
     * @deprecated in 6.0.0-beta.4. Only the legacy element index renders trigger markup.
     */
    public function getTriggerHtml(): ?string
    {
        return null;
    }

    public function getConfirmationMessage(): ?string
    {
        return null;
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        return true;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getResponse(): ?Response
    {
        return $this->response;
    }

    protected function setMessage(string $message): void
    {
        $this->message = $message;
    }

    protected function setResponse(Response $response): void
    {
        $this->response = $response;
    }
}
