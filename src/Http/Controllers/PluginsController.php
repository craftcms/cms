<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettingsUi;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Url;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class PluginsController
{
    use RespondsWithFlash;

    public function __construct(
        private Plugins $plugins,
        private GeneralConfig $generalConfig,
        private PluginSettingsUi $settingsUi,
    ) {}

    public function index(): CpScreenResponse
    {
        $info = $this->plugins
            ->getAllPluginInfo()
            ->sortBy([
                ['isEnabled', 'desc'],
                ['isInstalled', 'desc'],
                ['name', 'asc'],
            ]);

        return new CpScreenResponse()
            ->title(t('Plugins'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(Url::cpUrl('settings')),
                new ActionItem()->label(t('Plugins')),
            ])
            ->inertiaPage('settings/Plugins', [
                'pluginInfo' => fn () => $info,
                'composerUnavailableReason' => fn () => $this->generalConfig->allowUpdates && $this->generalConfig->allowAdminChanges && currentUser()?->can('performUpdates')
                    ? app(Composer::class)->getUnavailableReason(forUi: true)
                    : null,
            ]);
    }

    public function install(Request $request, string $handle): Response
    {
        $request->validate([
            'edition' => ['nullable', 'string'],
        ]);

        $success = $this->plugins->installPlugin(
            handle: $handle,
            edition: $request->input('edition'),
        );

        return $success
            ? $this->asSuccess(t('Plugin installed.'), $this->pluginData($handle))
            : $this->asFailure(t('Couldn’t install plugin.'));
    }

    public function switchEdition(Request $request, string $handle): Response
    {
        $request->validate([
            'edition' => ['required', 'string'],
        ]);

        $this->plugins->switchEdition($handle, $request->input('edition'));

        return $this->asSuccess(t('Plugin edition changed.'), $this->pluginData($handle));
    }

    public function uninstall(string $handle): Response
    {
        $success = $this->plugins->uninstallPlugin($handle);

        return $success ?
            $this->asSuccess(t('Plugin uninstalled.'), $this->pluginData($handle)) :
            $this->asFailure(t('Couldn’t uninstall plugin.'));
    }

    public function enable(string $handle): Response
    {
        $success = $this->plugins->enablePlugin($handle);

        return $success ?
            $this->asSuccess(t('Plugin enabled.'), $this->pluginData($handle)) :
            $this->asFailure(t('Couldn’t enable plugin.'));
    }

    public function disable(string $handle): Response
    {
        $success = $this->plugins->disablePlugin($handle);

        return $success ?
            $this->asSuccess(t('Plugin disabled.'), $this->pluginData($handle)) :
            $this->asFailure(t('Couldn’t disable plugin.'));
    }

    /**
     * Enables every installed plugin that's disabled.
     */
    public function enableAll(): Response
    {
        $success = true;

        foreach ($this->installedPluginHandles() as $handle) {
            if (! $this->plugins->isPluginEnabled($handle) && ! $this->plugins->enablePlugin($handle)) {
                $success = false;
            }
        }

        return $success ?
            $this->asSuccess(t('Plugins enabled.')) :
            $this->asFailure(t('Couldn’t enable all plugins.'));
    }

    /**
     * Disables every enabled plugin.
     */
    public function disableAll(): Response
    {
        $success = true;

        foreach ($this->installedPluginHandles() as $handle) {
            if ($this->plugins->isPluginEnabled($handle) && ! $this->plugins->disablePlugin($handle)) {
                $success = false;
            }
        }

        return $success ?
            $this->asSuccess(t('Plugins disabled.')) :
            $this->asFailure(t('Couldn’t disable all plugins.'));
    }

    /**
     * The plugin's row on the Plugins page as it is now, so the page can
     * update it without reloading.
     *
     * @return array{plugin: array<string, mixed>}
     */
    private function pluginData(string $handle): array
    {
        return ['plugin' => ['handle' => $handle, ...$this->plugins->getPluginInfo($handle)]];
    }

    /** @return list<string> */
    private function installedPluginHandles(): array
    {
        return array_values(array_filter(
            array_keys($this->plugins->getComposerPluginInfo() ?? []),
            $this->plugins->isPluginInstalled(...),
        ));
    }

    public function editSettings(string $handle, ?PluginInterface $plugin = null): mixed
    {
        if ($plugin === null && ($plugin = $this->plugins->getPlugin($handle)) === null) {
            abort(404, 'Plugin not found.');
        }

        if (! $this->generalConfig->allowAdminChanges) {
            if (! $plugin->hasReadOnlyCpSettings) {
                abort(403, 'Administrative changes are disallowed in this environment.');
            }

            return $plugin->getReadOnlySettingsResponse();
        }

        return $plugin->getSettingsResponse();
    }

    public function saveSettings(Request $request, string $handle): Response
    {
        $request->validate([
            'settings' => ['nullable', 'array'],
        ]);

        $plugin = $this->plugins->getPlugin($handle);

        abort_if(is_null($plugin), 404, 'Plugin not found.');

        // Save and continue editing posts no `redirect`. Return to the settings
        // page, as Craft 5's form did, rather than to the Referer, which browsers
        // may trim to the site's origin. Legacy forms that post the
        // `plugins/save-plugin-settings` action from their own pages still go
        // back to them.
        $settingsUrl = $request->expectsJson() || $request->isActionRequest()
            ? null
            : Url::cpUrl("settings/plugins/{$handle}");

        $requestClass = $plugin->getSettingsRequestClass();
        $settings = $request->input('settings', []);

        if (is_subclass_of($requestClass, FormRequest::class)) {
            $request = app($requestClass);
            $settings = $request->safe()->input('settings', []);
        }

        if (! $this->plugins->savePluginSettings($plugin, $settings)) {
            $errors = [];

            foreach ($plugin->getSettings()?->errors()->getMessages() ?? [] as $attribute => $messages) {
                $errors["settings.$attribute"] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        return $this->asSuccess(t('Plugin settings saved.'), redirect: $this->getPostedRedirectUrl() ?? $settingsUrl);
    }

    public function renderSettingsUi(Request $request, string $handle): JsonResponse
    {
        $data = $request->validate([
            'values' => ['required', 'array'],
            'scope' => ['required', 'array', 'min:1'],
            'scope.0' => ['required', 'in:settings'],
            'scope.*' => ['string'],
        ]);
        $plugin = $this->plugins->getPlugin($handle);

        abort_if(is_null($plugin), 404, 'Plugin not found.');

        return new JsonResponse([
            'ui' => $this->settingsUi->refresh($plugin, $data['values'], $data['scope']),
        ]);
    }
}
