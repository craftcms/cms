<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements\Users;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Field as FieldType;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\TextField;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Security;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class EmailField extends TextField
{
    #[Override]
    public bool $mandatory = true;

    #[Override]
    public string $attribute = 'email';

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
            'warning',
        ]));
    }

    /**
     * People’s email addresses are personal data.
     */
    #[Override]
    public function sensitiveByDefault(): bool
    {
        return true;
    }

    /**
     * Email addresses are redacted and hashed as addresses on the reserved `example.invalid` domain, as Email fields
     * mask theirs.
     */
    #[Override]
    public function exportMasks(): array
    {
        return array_map(fn (array $mask): array => $mask['value'] === FieldType::EXPORT_MASK_REDACT
            ? [...$mask, 'info' => t('Replace with <code>redacted@example.invalid</code>.')]
            : $mask, [...parent::exportMasks(), ...$this->redactAndHashExportMasks()]);
    }

    /**
     * Returns an address on the reserved `example.invalid` domain, which can never receive email.
     */
    #[Override]
    public function redactValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true) ? $value : 'redacted@example.invalid';
    }

    /**
     * Returns the hash as an address on the reserved `example.invalid` domain, which can never receive email. The
     * hash is 64 characters, the most an address allows before the `@`.
     */
    #[Override]
    public function hashValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true) ? $value : Security::exportHash($value).'@example.invalid';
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
            'warning',
        ]);
    }

    public function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return t('Email');
    }

    #[Override]
    protected function warningText(?ElementInterface $element = null, bool $static = false): ?string
    {
        /** @var User $element */
        if (
            Edition::get()->value >= Edition::Pro->value &&
            ProjectConfig::get('users.requireEmailVerification') &&
            ! $element->getIsDraft() &&
            ! Gate::check('administrateUsers')
        ) {
            return t('New email addresses must be verified before taking effect.');
        }

        return null;
    }

    #[Override]
    protected function uiControl(FieldLayoutElementContext $context): ?Control
    {
        $element = $context->element;

        if ($element && ! $element instanceof User) {
            throw new InvalidArgumentException(sprintf('%s can only be used in user field layouts.', self::class));
        }

        if ($element && ! $element->getIsCurrent() && ! $element->getIsDraft() && ! $this->canChangeEmail($element)) {
            return null;
        }

        return parent::uiControl($context);
    }

    #[Override]
    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if ($element) {
            if (! $element instanceof User) {
                throw new InvalidArgumentException(sprintf('%s can only be used in user field layouts.', self::class));
            }

            if (
                ! $element->getIsCurrent() &&
                ! $element->getIsDraft() &&
                ! $this->canChangeEmail($element)
            ) {
                return null;
            }

            HtmlStack::jsWithVars(fn ($id): string => <<<JS
new Craft.ElevatedSessionForm($('#' + $id).closest('form'), ['#' + $id]);
JS, [
                InputNamespace::namespaceId($this->attribute),
            ]);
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
            'autocomplete' => $element->getIsCurrent() ? 'email' : 'off',
            'data' => ['lpignore' => 'true'],
        ];
    }

    #[Override]
    protected function fieldErrors(?ElementInterface $element = null): array
    {
        if (! $element) {
            return [];
        }

        return array_merge($element->errors()->get('email'), $element->errors()->get('unverifiedEmail'));
    }

    #[Override]
    protected function uiIcon(): ?string
    {
        return 'at';
    }

    /**
     * Returns whether the current user may change another user’s email.
     * Only admins can change an admin’s email, even with administrateUsers permissions.
     */
    private function canChangeEmail(User $user): bool
    {
        return Gate::check('administrateUsers') && (! $user->admin || currentUser()?->isAdmin());
    }
}
