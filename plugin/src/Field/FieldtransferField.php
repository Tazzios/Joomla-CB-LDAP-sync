<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;

defined('_JEXEC') or die;

/** Knoppen voor export en import van de veldkoppeling, zoals in Universal buttons. Heeft zelf geen waarde. */
class FieldtransferField extends FormField
{
    protected $type = 'Fieldtransfer';

    protected function getInput()
    {
        Factory::getApplication()->getDocument()->getWebAssetManager()->registerAndUseScript(
            'plg_task_cbldapsync.fieldtransfer',
            'plg_task_cbldapsync/fieldtransfer.js',
            ['version' => 'auto'],
            ['defer' => true]
        );

        $t = fn(string $key): string => htmlspecialchars(Text::_('PLG_TASK_CBLDAPSYNC_TRANSFER_' . $key), ENT_QUOTES, 'UTF-8');

        return <<<HTML
            <div class="cbls-transfer d-flex flex-wrap align-items-center gap-2"
                data-text-invalid="{$t('INVALID')}" data-text-done="{$t('DONE')}" data-text-unknown="{$t('UNKNOWN')}"
                data-text-none="{$t('NONE_SELECTED')}" data-text-empty="{$t('EMPTY')}" data-text-nothing-new="{$t('NOTHING_NEW')}">
                <button type="button" class="btn btn-secondary cbls-export" aria-expanded="false"><span class="icon-download" aria-hidden="true"></span> {$t('EXPORT')}</button>
                <button type="button" class="btn btn-secondary cbls-import" aria-expanded="false"><span class="icon-upload" aria-hidden="true"></span> {$t('IMPORT')}</button>
                <input type="file" class="d-none cbls-import-file" accept=".json,application/json">
                <div class="w-100 card card-body cbls-export-panel" hidden>
                    <p class="mb-2">{$t('CHOOSE')}</p>
                    <div class="d-flex gap-2 mb-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary cbls-export-all">{$t('ALL')}</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary cbls-export-none">{$t('NONE')}</button>
                    </div>
                    <div class="cbls-export-list mb-2"></div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-primary cbls-export-download"><span class="icon-download" aria-hidden="true"></span> {$t('DOWNLOAD')}</button>
                        <button type="button" class="btn btn-secondary cbls-cancel">{$t('CANCEL')}</button>
                    </div>
                </div>
                <div class="w-100 card card-body cbls-import-panel" hidden>
                    <label class="form-label" for="{$this->id}_mode">{$t('MODE')}</label>
                    <select class="form-select w-auto mb-2 cbls-import-mode" id="{$this->id}_mode">
                        <option value="append">{$t('APPEND')}</option>
                        <option value="replace">{$t('REPLACE')}</option>
                    </select>
                    <div class="alert alert-warning cbls-replace-warning" hidden>{$t('REPLACE_WARNING')}</div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-primary cbls-import-choose"><span class="icon-upload" aria-hidden="true"></span> {$t('CHOOSE_FILE')}</button>
                        <button type="button" class="btn btn-secondary cbls-cancel">{$t('CANCEL')}</button>
                    </div>
                    <div class="alert alert-warning mt-3 mb-0 cbls-duplicates" role="alert" hidden>
                        <p class="mb-2">{$t('DUPLICATES')} <strong class="cbls-duplicate-list"></strong></p>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary cbls-duplicate-skip">{$t('SKIP')}</button>
                            <button type="button" class="btn btn-secondary cbls-duplicate-overwrite">{$t('OVERWRITE')}</button>
                            <button type="button" class="btn btn-secondary cbls-cancel">{$t('CANCEL')}</button>
                        </div>
                    </div>
                </div>
                <div class="w-100 cbls-msg" role="status"></div>
            </div>
            HTML;
    }
}
