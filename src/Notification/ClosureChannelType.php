<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use Closure;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Rules\EnvValueRule;

use function CraftCms\Cms\t;

/**
 * A channel type defined with {@see ChannelTypes::extend()}.
 *
 * Its settings are required text fields, which may reference environment variables.
 *
 * @internal
 *
 * @since 6.0.0
 */
class ClosureChannelType extends Component implements ChannelTypeInterface
{
    /**
     * @param  array<string, string>  $fields  Setting labels, indexed by setting name
     * @param  Closure(NotificationMessage, array<string, string|null>): mixed  $messageCallback
     * @param  (Closure(array<string, string|null>): mixed)|null  $routeCallback
     * @param  list<string>|null  $sensitiveFields  Settings that hold credentials, or `null` for all of them
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        private readonly string $typeHandle,
        private readonly string $typeLabel,
        private readonly string $typeChannel,
        private readonly array $fields,
        private readonly Closure $messageCallback,
        private readonly ?Closure $routeCallback,
        private readonly string $typeIcon,
        private readonly ?array $sensitiveFields = null,
        private array $settings = [],
    ) {
        parent::__construct();

        $this->settings = array_intersect_key($settings, $fields);
    }

    public function handle(): string
    {
        return $this->typeHandle;
    }

    public function label(): string
    {
        return $this->typeLabel;
    }

    public function icon(): string
    {
        return $this->typeIcon;
    }

    public function laravelChannel(): string
    {
        return $this->typeChannel;
    }

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return array_map(static fn (): EnvValueRule => new EnvValueRule(['required', 'string']), $this->fields);
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->settings;
    }

    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make(array_map(
            fn (string $label, string $name): Field => Field::make($label, Text::make($name)
                ->value(is_string($this->settings[$name] ?? null) ? $this->settings[$name] : null)
                ->suggestEnvVars())
                ->tip(t('Type <kbd>$</kbd> to choose an environment variable.'))
                ->required(),
            $this->fields,
            array_keys($this->fields),
        ));
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    /** @return list<string> */
    public function sensitiveSettings(): array
    {
        return $this->sensitiveFields ?? array_keys($this->fields);
    }

    public function route(): mixed
    {
        $settings = $this->parsedSettings();

        return $this->routeCallback !== null
            ? ($this->routeCallback)($settings)
            : reset($settings);
    }

    public function message(NotificationMessage $message): mixed
    {
        return ($this->messageCallback)($message, $this->parsedSettings());
    }

    /** @return array<string, string|null> */
    private function parsedSettings(): array
    {
        return array_map(
            static fn (mixed $value): ?string => is_string($value) ? Env::parse($value) : null,
            array_replace(array_fill_keys(array_keys($this->fields), null), $this->settings),
        );
    }
}
