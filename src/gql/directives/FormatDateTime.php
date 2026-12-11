<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\directives;

use Craft;
use craft\gql\base\Directive;
use craft\gql\GqlEntityRegistry;
use craft\helpers\StringHelper;
use craft\i18n\Locale;
use DateTime;
use GraphQL\Error\UserError;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Directive as GqlDirective;
use GraphQL\Type\Definition\FieldArgument;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;

/**
 * Class FormatDateTime
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class FormatDateTime extends Directive
{
    public const DEFAULT_FORMAT = 'Y-m-d\TH:i:sP';
    public const DEFAULT_TIMEZONE = 'UTC';
    /** @since 5.13.0 */
    public const DEFAULT_DATE_FORMAT = 'Y-m-d';
    /** @since 5.13.0 */
    public const DEFAULT_TIME_FORMAT = 'H:i:sP';
    /** @since 5.13.0 */
    public const OUTPUT_DATETIME = 'datetime';
    /** @since 5.13.0 */
    public const OUTPUT_DATE = 'date';
    /** @since 5.13.0 */
    public const OUTPUT_TIME = 'time';

    /**
     * @inheritdoc
     */
    public static function create(): GqlDirective
    {
        $typeName = static::name();

        return GqlEntityRegistry::getOrCreate($typeName, fn(): self => new self([
            'name' => $typeName,
            'locations' => [
                DirectiveLocation::FIELD,
            ],
            'args' => [
                new FieldArgument([
                    'name' => 'format',
                    'type' => Type::string(),
                    'defaultValue' => self::DEFAULT_FORMAT,
                    'description' => 'The format to use. Can be `short`, `medium`, `long`, `full`, an [ICU date format](http://userguide.icu-project.org/formatparse/datetime), or a [PHP date format](https://www.php.net/manual/en/function.date.php). Defaults to the [Atom date time format](https://www.php.net/manual/en/class.datetimeinterface.php#datetime.constants.atom]).',
                ]),
                new FieldArgument([
                    'name' => 'timezone',
                    'type' => Type::string(),
                    'description' => 'The full name of the timezone (e.g., America/New_York). Defaults to ' . self::defaultTimeZone() . ' if no timezone set on the field.',
                    'defaultValue' => self::defaultTimeZone(),
                ]),
                new FieldArgument([
                    'name' => 'locale',
                    'type' => Type::string(),
                    'description' => 'The locale to use when formatting the date. (E.g., en-US)',
                ]),
                new FieldArgument([
                    'name' => 'output',
                    'type' => Type::string(),
                    'defaultValue' => self::OUTPUT_DATETIME,
                    'description' => 'Which part of the date to output: `datetime`, `date`, or `time`. With `date` or `time`, `format` defaults to `' . self::DEFAULT_DATE_FORMAT . '` or `' . self::DEFAULT_TIME_FORMAT . '`, and `short`, `medium`, `long`, and `full` use the locale’s date or time format.',
                ]),
                new FieldArgument([
                    'name' => 'withTimeZone',
                    'type' => Type::boolean(),
                    'description' => 'Whether the time zone abbreviation should be appended to the formatted time.',
                    'defaultValue' => false,
                ]),
            ],
            'description' => 'Formats a date in the desired format. Can be applied to all fields, only changes output of DateTime fields.',
        ]));
    }

    /**
     * @inheritdoc
     */
    public static function name(): string
    {
        return 'formatDateTime';
    }

    /**
     * @inheritdoc
     */
    public static function apply(mixed $source, mixed $value, array $arguments, ResolveInfo $resolveInfo): mixed
    {
        if ($value instanceof DateTime) {
            /** @var DateTime $value */
            $output = $arguments['output'] ?? self::OUTPUT_DATETIME;
            $format = $arguments['format'] ?? self::DEFAULT_FORMAT;

            // The format argument always defaults to the date time format, so swap in the output's own default
            if ($format === self::DEFAULT_FORMAT) {
                $format = match ($output) {
                    self::OUTPUT_DATE => self::DEFAULT_DATE_FORMAT,
                    self::OUTPUT_TIME => self::DEFAULT_TIME_FORMAT,
                    default => $format,
                };
            }

            // Is this a custom PHP date format?
            if (!in_array($format, [Locale::LENGTH_SHORT, Locale::LENGTH_MEDIUM, Locale::LENGTH_LONG, Locale::LENGTH_FULL], true)) {
                if (str_starts_with($format, 'icu:')) {
                    $format = substr($format, 4);
                } else {
                    $format = StringHelper::ensureLeft($format, 'php:');
                }
            }

            if (!empty($arguments['locale'])) {
                $formatter = Craft::$app->getI18n()->getLocaleById($arguments['locale'])->getFormatter();
            } else {
                $formatter = Craft::$app->getFormatter();
            }

            $formatter->datetimeFormat = $format;

            // Leave timezone alone, unless directed to modify with arguments.
            if (!empty($arguments['timezone'])) {
                $timezone = $arguments['timezone'];
            } else {
                $timezone = $value->getTimezone()->getName();
            }

            $formatter->timeZone = $timezone;

            $withTimeZone = $arguments['withTimeZone'] ?? false;
            $value = match ($output) {
                self::OUTPUT_DATE => $formatter->asDate($value, $format),
                self::OUTPUT_TIME => $formatter->asTime($value, $format, $withTimeZone),
                self::OUTPUT_DATETIME => $formatter->asDatetime($value, $format, $withTimeZone),
                default => throw new UserError("Invalid output: $output"),
            };
        }

        return $value;
    }

    /**
     * Returns the default time zone to be used.
     *
     * @since 4.0.0
     */
    public static function defaultTimeZone(): string
    {
        return Craft::$app->getConfig()->getGeneral()->setGraphqlDatesToSystemTimeZone ? Craft::$app->getTimeZone() : self::DEFAULT_TIMEZONE;
    }
}
