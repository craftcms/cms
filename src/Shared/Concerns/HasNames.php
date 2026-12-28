<?php

declare(strict_types=1);

namespace CraftCms\Cms\Shared\Concerns;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Shared\Nameparser\CustomLanguage;
use TheIconic\NameParser\Language\English;
use TheIconic\NameParser\Language\German;
use TheIconic\NameParser\Parser as NameParser;
use TheIconic\NameParser\Part\Firstname;
use TheIconic\NameParser\Part\Lastname;

trait HasNames
{
    #[ElementProperty(ElementPropertyType::String, 'The {element}’s full name.', nullable: true, readable: true)]
    public ?string $fullName = null;

    #[ElementProperty(ElementPropertyType::String, 'The {element}’s first name.', nullable: true, readable: true)]
    public ?string $firstName = null;

    #[ElementProperty(ElementPropertyType::String, 'The {element}’s last name.', nullable: true, readable: true)]
    public ?string $lastName = null;

    protected function normalizeNames(): void
    {
        $properties = ['fullName', 'firstName', 'lastName'];

        foreach ($properties as $property) {
            if (isset($this->{$property}) && trim($this->{$property}) === '') {
                $this->{$property} = null;
            }
        }
    }

    /**
     * Parses `fullName` if set, or sets it based on `firstName` and `lastName`.
     */
    protected function prepareNamesForSave(): void
    {
        if ($this->fullName !== null) {
            // if firstName/lastName are also set, just leave them alone
            // (https://github.com/craftcms/cms/issues/14665)
            if ($this->firstName !== null || $this->lastName !== null) {
                return;
            }

            $languages = [
                // Load our custom language file first so config settings can override the defaults
                new CustomLanguage(
                    Cms::config()->users->extraNameSuffixes,
                    Cms::config()->users->extraNameSalutations,
                    Cms::config()->users->extraLastNamePrefixes,
                ),
                new English,
                new German,
            ];
            $name = new NameParser($languages)->parse($this->fullName);
            // The parser can split a single multibyte letter into two initials.
            foreach ($name->getParts() as $part) {
                if (($part instanceof Firstname || $part instanceof Lastname) && ! mb_check_encoding($part->getValue(), 'UTF-8')) {
                    $name = new NameParser($languages)->setMaxCombinedInitials(1)->parse($this->fullName);
                    break;
                }
            }

            $this->firstName = $name->getFirstname() ?: null;
            $this->lastName = $name->getLastname() ?: null;

            // Re-extract the first and last names from the full name to ensure casing doesn't change
            // see https://github.com/craftcms/cms/issues/14723
            if ($this->firstName !== null) {
                $firstNameOffset = mb_stripos($this->fullName, $this->firstName);
                if ($firstNameOffset !== false) {
                    $this->firstName = mb_substr($this->fullName, $firstNameOffset, mb_strlen($this->firstName));
                }
            }
            if ($this->lastName !== null) {
                $lastNameOffset = mb_stripos($this->fullName, $this->lastName,
                    isset($firstNameOffset) && $firstNameOffset !== false
                        ? $firstNameOffset + mb_strlen((string) $this->firstName) : 0,
                );
                if ($lastNameOffset !== false) {
                    $this->lastName = mb_substr($this->fullName, $lastNameOffset, mb_strlen($this->lastName));
                }
            }
        } elseif ($this->firstName !== null || $this->lastName !== null) {
            $this->fullName = trim("$this->firstName $this->lastName") ?: null;
        }
    }
}
