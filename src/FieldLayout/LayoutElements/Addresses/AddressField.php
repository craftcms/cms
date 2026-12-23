<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements\Addresses;

use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Address as AddressControl;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * AddressField represents an Address field that can be included within an Address field layout designer.
 *
 * @since 6.0.0
 */
class AddressField extends BaseField
{
    /**
     * People’s addresses are personal data.
     */
    #[Override]
    public function sensitiveByDefault(): bool
    {
        return true;
    }

    /**
     * Addresses can be redacted and hashed, as any text up to 255 characters passes the validation of their lines,
     * locality, postal code and other parts.
     */
    #[Override]
    public function exportMasks(): array
    {
        return [...parent::exportMasks(), ...$this->redactAndHashExportMasks()];
    }

    public function attribute(): string
    {
        return 'address';
    }

    #[Override]
    public function mandatory(): bool
    {
        return true;
    }

    #[Override]
    public function hasCustomWidth(): bool
    {
        return false;
    }

    #[Override]
    public function previewable(): bool
    {
        return true;
    }

    #[Override]
    public function previewHtml(ElementInterface $element): string
    {
        /** @var Address $element */
        return Html::tag('div', app(Addresses::class)->formatAddress($element), [
            'class' => 'no-truncate',
        ]);
    }

    #[Override]
    protected function showLabel(): bool
    {
        return false;
    }

    #[Override]
    protected function uiControl(FieldLayoutElementContext $context): ?Control
    {
        if (! $context->element instanceof Address) {
            throw new InvalidArgumentException(sprintf('%s can only be used in address field layouts.', self::class));
        }

        return AddressControl::make('address')
            ->countryCode($context->element->countryCode)
            ->belongsToCurrentUser($context->element->getBelongsToCurrentUser())
            ->value($context->element->toArray([
                'addressLine1',
                'addressLine2',
                'addressLine3',
                'administrativeArea',
                'locality',
                'dependentLocality',
                'postalCode',
                'sortingCode',
            ]));
    }

    protected function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        // we need it for the card view designer
        return t('Address');
    }

    #[Override]
    protected function selectorLabel(): ?string
    {
        return t('Address');
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if ($element instanceof Address) {
            return $this->previewHtml($element);
        }
        $address = new Address([
            'countryCode' => 'US',
            'administrativeArea' => 'AK',
            'addressLine1' => 'Address Line 1',
            'locality' => 'Some City',
            'postalCode' => '12345',
        ]);

        return Html::tag('div', app(Addresses::class)->formatAddress($address), [
            'class' => 'no-truncate',
        ]);
    }

    #[Override]
    protected function uiIcon(): ?string
    {
        return 'map-location';
    }
}
