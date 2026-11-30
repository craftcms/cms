<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\ChannelTypes;

use Closure;
use CraftCms\Cms\Email\Data\EmailSettings;
use CraftCms\Cms\Notification\ChannelType;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Notifications\Messages\MailMessage;

use function CraftCms\Cms\t;

/**
 * Sends notifications by email to fixed addresses, such as a team’s shared inbox.
 *
 * @since 6.0.0
 */
class EmailAddressesChannelType extends ChannelType
{
    /** Comma-separated email addresses, or an environment variable that holds them */
    public ?string $addresses = null;

    public function handle(): string
    {
        return 'emailAddresses';
    }

    public function label(): string
    {
        return t('Email addresses');
    }

    #[\Override]
    public function icon(): string
    {
        return 'envelope';
    }

    public function laravelChannel(): string
    {
        return 'mail';
    }

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'addresses' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $addresses = $this->route();

                    if ($addresses === [] || array_filter($addresses, static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) === false) !== []) {
                        $fail(t('Enter valid email addresses, separated by commas.'));
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    #[\Override]
    public function attributeLabels(): array
    {
        return [
            'addresses' => t('Email Addresses'),
        ];
    }

    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            Field::make(t('Email Addresses'), Text::make('addresses')
                ->value($this->addresses)
                ->suggestEnvVars())
                ->tip(t('Type <kbd>$</kbd> to choose an environment variable.'))
                ->instructions(t('Separate addresses with commas.'))
                ->required(),
        ]);
    }

    /** @return list<string> */
    #[\Override]
    public function sensitiveSettings(): array
    {
        return [];
    }

    /** @return list<string> */
    public function route(): array
    {
        $addresses = Env::parse($this->addresses) ?? '';

        return array_values(array_filter(array_map(trim(...), explode(',', $addresses))));
    }

    public function message(NotificationMessage $message): MailMessage
    {
        $settings = EmailSettings::fromProjectConfig()->resolveForSite();
        $mail = new MailMessage()
            ->subject($message->title)
            ->line($message->message);

        // Mail messages have one action button, so other actions become links.
        foreach ($message->actions() as $i => $action) {
            if ($i === 0) {
                $mail->action($action->label, $action->url);
            } else {
                $mail->line(sprintf('[%s](%s)', $action->label, $action->url));
            }
        }

        if ($settings->fromEmail) {
            $mail->from($settings->fromEmail, $settings->fromName);
        }

        if ($settings->replyToEmail) {
            $mail->replyTo($settings->replyToEmail);
        }

        if ($settings->mailer) {
            $mail->mailer($settings->mailer);
        }

        return $mail;
    }
}
