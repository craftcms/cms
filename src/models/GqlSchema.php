<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\models;

use craft\base\Model;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\records\GqlSchema as GqlSchemaRecord;
use craft\validators\UniqueValidator;

/**
 * GraphQL schema class
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class GqlSchema extends Model
{
    /**
     * @var int|null ID
     */
    public ?int $id = null;

    /**
     * @var string|null Schema name
     */
    public ?string $name = null;

    /**
     * @var array The schema’s scope
     */
    public array $scope = [];

    /**
     * @var bool Whether this schema is public
     */
    public bool $isPublic = false;

    public ?string $uid = null;

    /**
     * @var User|null The user an authenticated schema was created for.
     *
     * Schema components should limit their results to what this user is permitted to access.
     *
     * @see \craft\services\Gql::getSchemaForUser()
     * @since 5.12.0
     */
    public ?User $user = null;

    /**
     * @var bool Whether the schema runs with the request’s session, for a first-party front end listed in the
     * <config5:statefulDomains> config setting.
     *
     * Schema components can use the session, such as a cart stored in it. Results aren’t cached.
     *
     * @since 5.13.0
     */
    public bool $session = false;

    /**
     * @var array Instance cache for the extracted scope pairs
     * @since 3.3.16
     */
    private array $_cachedPairs = [];

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['name'], 'required'];
        $rules[] = [
            ['name'],
            UniqueValidator::class,
            'targetClass' => GqlSchemaRecord::class,
        ];

        return $rules;
    }

    /**
     * Use the translated group name as the string representation.
     */
    public function __toString(): string
    {
        return $this->name;
    }

    /**
     * Return whether this schema can perform an action
     *
     */
    public function has(string $name): bool
    {
        return in_array($name, $this->scope, true);
    }

    /**
     * Return all scope pairs.
     *
     * @since 3.3.16
     */
    public function getAllScopePairs(): array
    {
        if (!empty($this->_cachedPairs)) {
            return $this->_cachedPairs;
        }
        foreach ($this->scope as $permission) {
            if (preg_match('/:([\w-]+)$/', $permission, $matches)) {
                $action = $matches[1];
                $permission = StringHelper::removeRight($permission, ':' . $action);
                $parts = explode('.', $permission);
                if (count($parts) === 2) {
                    $this->_cachedPairs[$action][$parts[0]][] = $parts[1];
                } elseif (count($parts) === 1) {
                    $this->_cachedPairs[$action][$parts[0]] = true;
                }
            }
        }
        return $this->_cachedPairs;
    }

    /**
     * Return all scope pairs.
     *
     * @since 3.3.16
     */
    public function getAllScopePairsForAction(string $action = 'read'): array
    {
        $pairs = $this->getAllScopePairs();
        return $pairs[$action] ?? [];
    }

    /**
     * Returns the schema’s config.
     *
     * @since 3.5.0
     */
    public function getConfig(): array
    {
        $config = [
            'name' => $this->name,
            'isPublic' => (bool)$this->isPublic,
        ];

        if ($this->scope) {
            $config['scope'] = $this->scope;
        }

        return $config;
    }
}
