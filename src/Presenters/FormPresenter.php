<?php

declare(strict_types=1);

namespace Noerd\Presenters;

use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\ModalPosition;
use Noerd\Helpers\ThemeHelper;
use Noerd\Models\NoerdLanguage;

/**
 * A form that edits no record of a resource, such as tenant settings, in the shape of a detail page.
 */
final class FormPresenter
{
    public function __construct(private readonly DetailPresenter $detail) {}

    public static function language(): ?string
    {
        try {
            return NoerdLanguage::selectedCode();
        } catch (MissingTenantContextException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function present(string $id, array $layout, array $values, string $saveUrl, bool $canSave, int|string|null $modelId = null, ?string $saveConfirm = null): array
    {
        $layout['fields'] = $this->detail->choiceOptions(is_array($layout['fields'] ?? null) ? $layout['fields'] : []);
        $fields = $layout['fields'];

        return [
            'page' => [
                'id' => $id,
                'modelId' => null,
                'canSave' => $canSave,
                'canDelete' => false,
                'modalPosition' => ModalPosition::of($layout),
                ...$this->detail->saveLabels($layout['saveLabel'] ?? null),
                'saveConfirm' => $saveConfirm === null ? null : __($saveConfirm),
                'deleteLabel' => null,
                'deleteMessage' => '',
                'shortcuts' => (object) ($canSave ? ['save' => (string) config('noerd.keyboard_shortcuts.save', 'ctrl+enter')] : []),
                'theme' => $layout['theme'] ?? ThemeHelper::current(),
                'modalTitle' => __((string) ($layout['title'] ?? '')),
                'description' => is_string($layout['description'] ?? null) && $layout['description'] !== '' ? __($layout['description']) : null,
                'actions' => $this->detail->actions($layout, $modelId, $values),
            ],
            'form' => [
                'tabs' => $this->detail->tabs($layout, $modelId, $values),
                'panels' => $this->detail->panels($layout, $modelId, $values, ! $canSave),
                'fields' => $this->detail->writableFields($fields),
                'currency' => CurrencyHelper::configForTenant(),
                'language' => self::language(),
            ],
            'record' => $values === [] ? (object) [] : DetailPresenter::inputValues($fields, $values),
            'version' => null,
            'urls' => ['save' => $saveUrl, 'destroy' => null, 'index' => null],
        ];
    }
}
