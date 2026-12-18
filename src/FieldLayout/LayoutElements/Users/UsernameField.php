<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements\Users;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\FieldLayout\Concerns\ImportableFieldLayoutElement;
use CraftCms\Cms\FieldLayout\Contracts\ImportableFieldLayoutElementInterface;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\TextField;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\User\Elements\User;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UsernameField extends TextField implements ImportableFieldLayoutElementInterface
{
    use ImportableFieldLayoutElement;

    #[Override]
    public bool $mandatory = true;

    #[Override]
    public string $attribute = 'username';

    #[Override]
    public ?int $maxlength = 255;

    #[Override]
    public bool $autofocus = true;

    public function __construct($config = [])
    {
        // We didn't start removing autofocus from fields() until 3.5.6
        parent::__construct(Arr::except($config, [
            'mandatory',
            'attribute',
            'translatable',
            'maxlength',
            'required',
            'autofocus',
        ]));
    }

    #[Override]
    public function fields(): array
    {
        return Arr::except(parent::fields(), [
            'mandatory',
            'attribute',
            'translatable',
            'maxlength',
            'required',
            'autofocus',
        ]);
    }

    public function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return t('Username');
    }

    #[Override]
    protected function uiControl(FieldLayoutElementContext $context): ?Control
    {
        return Cms::config()->users->useEmailAsUsername ? null : parent::uiControl($context);
    }

    #[Override]
    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (Cms::config()->users->useEmailAsUsername) {
            return null;
        }

        return parent::inputHtml($element, $static);
    }

    /** @return array<string, string|array<string, string>> */
    #[Override]
    protected function inputAttributes(?ElementInterface $element = null, bool $static = false): array
    {
        if (! $element instanceof User) {
            throw new InvalidArgumentException(sprintf('%s can only be used in user field layouts.', self::class));
        }

        return [
            'autocomplete' => $element->getIsCurrent() ? 'username' : 'off',
        ];
    }

    #[Override]
    public function canBeMatchCriteria(): bool
    {
        return true;
    }

    #[Override]
    protected function uiIcon(): ?string
    {
        return 'user';
    }
}
