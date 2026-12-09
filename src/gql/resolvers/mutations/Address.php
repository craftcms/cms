<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\resolvers\mutations;

use Craft;
use craft\elements\Address as AddressElement;
use craft\elements\User;
use craft\gql\base\ElementMutationResolver;
use craft\gql\mutations\Address as AddressMutation;
use craft\helpers\Gql;
use GraphQL\Error\Error;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\ResolveInfo;
use Throwable;

/**
 * Class Address
 *
 * Saves and deletes the addresses in users’ address books. Users can change their own addresses, and users who can
 * edit other users (admins, and users with the “Edit users” permission) can change theirs.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class Address extends ElementMutationResolver
{
    /**
     * Saves an address.
     *
     * @param mixed $source
     * @param array $arguments
     * @param mixed $context
     * @param ResolveInfo $resolveInfo
     * @return AddressElement
     * @throws Throwable
     */
    public function saveAddress(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): AddressElement
    {
        $user = $this->requireUser('save');
        $ownerId = $arguments['ownerId'] ?? null;
        unset($arguments['ownerId']);

        if (!empty($arguments['id']) || !empty($arguments['uid'])) {
            $query = AddressElement::find();
            $address = (!empty($arguments['uid']) ? $query->uid($arguments['uid']) : $query->id($arguments['id']))->one();

            // The same error whether the address doesn't exist, isn't in an address book, or isn't the user's to change
            if (!$address || !$this->isInAddressBook($address)) {
                throw new Error('Unable to perform the action.');
            }

            // Authorize before saying anything else about the address, such as who owns it
            $this->requireUserAuthorization($address, 'save');

            // An address stays with the user it was created for
            if ($ownerId && (int)$ownerId !== $address->getPrimaryOwnerId()) {
                throw new UserError('An address’s owner can’t be changed.');
            }
        } else {
            $owner = $ownerId ? User::find()->id($ownerId)->status(null)->one() : $user;

            // The same error for users that don't exist as for users that can't be edited, so users can't be probed
            if (!$owner) {
                throw new Error('Unable to perform the action.');
            }

            $address = new AddressElement();
            $address->setPrimaryOwner($owner);
            $address->setOwner($owner);

            // Authorize before validating anything
            $this->requireUserAuthorization($address, 'save');

            if (empty($arguments['countryCode'])) {
                throw new UserError('A country code is required.');
            }
        }

        // Updates can leave the country alone, but not blank it (it can't be null)
        if (array_key_exists('countryCode', $arguments) && empty($arguments['countryCode'])) {
            throw new UserError('A country code is required.');
        }

        // The base population method sets properties one at a time, which skips the name handling in
        // Address::setAttributes(). Reset the names that are derived from the ones being set, or the old ones stick around
        if (array_key_exists('firstName', $arguments) || array_key_exists('lastName', $arguments)) {
            $address->fullName = null;
        } elseif (array_key_exists('fullName', $arguments)) {
            $address->firstName = $address->lastName = null;
        }

        $address = $this->populateElementWithData($address, $arguments, $resolveInfo);
        $address = $this->saveElement($address);

        return AddressElement::find()->id($address->id)->one();
    }

    /**
     * Deletes an address.
     *
     * @param mixed $source
     * @param array $arguments
     * @param mixed $context
     * @param ResolveInfo $resolveInfo
     * @return bool
     * @throws Throwable
     */
    public function deleteAddress(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): bool
    {
        $this->requireUser('delete');

        $address = AddressElement::find()->id($arguments['id'])->one();

        // The same error whether the address doesn't exist or isn't the user's to delete, so IDs can't be probed
        if (!$address || !$this->isInAddressBook($address)) {
            throw new Error('Unable to perform the action.');
        }

        $this->requireUserAuthorization($address, 'delete');

        return Craft::$app->getElements()->deleteElement($address);
    }

    /**
     * Returns the authenticated user, if the schema can perform the action.
     *
     * @param string $action
     * @return User
     * @throws Error
     */
    private function requireUser(string $action): User
    {
        if (!AddressMutation::canSchema($action)) {
            throw new Error('Unable to perform the action.');
        }

        /** @var User */
        return Gql::getSchemaUser();
    }

    /**
     * Returns whether an address is in a user’s address book, as opposed to belonging to something else, like an
     * order or an Addresses field.
     *
     * @param AddressElement $address
     * @return bool
     */
    private function isInAddressBook(AddressElement $address): bool
    {
        return $address->fieldId === null && $address->getOwner() instanceof User;
    }
}
