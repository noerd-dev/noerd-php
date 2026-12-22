<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

/**
 * The setup screens in layouts of the suite: a project may ship its own YAML for each of them.
 */
trait SetupScreenLayouts
{
    protected function fakeUserScreens(): void
    {
        fakeScreenLayout('setup::noerd-users-list', fn(): array => [
            'title' => 'Zz Accounts',
            'access' => 'admin',
            'channels' => ['screen'],
            'defaultSort' => ['field' => 'name', 'direction' => 'asc'],
            'filters' => [['field' => 'tenant_id', 'label' => 'Zz Access', 'options' => ['picklist' => 'noerdUserTenants']]],
            'columns' => [
                ['field' => 'name', 'label' => 'Zz Name'],
                ['field' => 'email', 'label' => 'Zz Email'],
                ['field' => 'profile_for_tenant', 'label' => 'Zz Profile', 'type' => 'badgeWithText'],
                ['field' => 'last_login_at', 'label' => 'Zz Last Login', 'type' => 'datetime'],
                ['field' => 'action', 'actions' => [['label' => 'Zz Login', 'action' => 'login_as_user']]],
            ],
        ]);

        fakeScreenLayout('setup::noerd-user-detail', fn(): array => [
            'title' => 'Zz Account',
            'access' => 'admin',
            'channels' => ['screen'],
            'actions' => [
                ['label' => 'Zz Password', 'route' => 'noerd.users.password', 'arguments' => ['modelId' => '$modelId']],
                ['label' => 'Zz Delete', 'route' => 'noerd.users.account.delete', 'arguments' => ['modelId' => '$modelId']],
            ],
            'tabs' => [['number' => 1, 'label' => 'Zz General']],
            'fields' => [
                ['field' => 'email', 'label' => 'Zz Email', 'type' => 'email'],
                ['field' => 'username', 'label' => 'Zz Username'],
                ['field' => 'name', 'label' => 'Zz Name'],
                ['field' => 'locale', 'label' => 'Zz Language', 'type' => 'select', 'options' => ['picklist' => 'userLanguages']],
                ['field' => 'format_locale', 'label' => 'Zz Locale', 'type' => 'select', 'options' => ['picklist' => 'formatLocales']],
                ['field' => 'send_password_reset_mail', 'label' => 'Zz Invite', 'type' => 'checkbox'],
                ['field' => 'memberships', 'label' => 'Zz Access', 'type' => 'tenantAccess'],
            ],
        ]);
    }

    /** Writes the files, so a test still lays its own layout over them; the next test gets the shipped ones back. */
    protected function writeLanguageScreens(): void
    {
        writeScreenYaml('setup::setup-languages-list', [
            'title' => 'Zz Languages',
            'access' => 'admin',
            'channels' => ['screen'],
            'defaultSort' => ['field' => 'sort_order', 'direction' => 'asc'],
            'actions' => [['label' => 'Zz New', 'route' => 'noerd.languages.create']],
            'columns' => [['field' => 'code', 'label' => 'Zz Code'], ['field' => 'name', 'label' => 'Zz Name', 'recordTitle' => true], ['field' => 'is_active', 'label' => 'Zz Active', 'type' => 'bool']],
        ], 'list');

        writeScreenYaml('setup::setup-language-detail', [
            'title' => 'Zz Language',
            'access' => 'admin',
            'channels' => ['screen'],
            'fields' => [
                ['field' => 'code', 'label' => 'Zz Code', 'type' => 'select', 'options' => ['picklist' => 'adminLanguages'], 'required' => true],
                ['field' => 'name', 'label' => 'Zz Name', 'required' => true],
                ['field' => 'sort_order', 'label' => 'Zz Order', 'type' => 'number'],
                ['field' => 'is_active', 'label' => 'Zz Active', 'type' => 'checkbox', 'default' => true],
                ['field' => 'is_default', 'label' => 'Zz Default', 'type' => 'checkbox'],
            ],
        ], 'detail');
    }

    protected function writeTenantScreens(): void
    {
        writeScreenYaml('setup::tenants-list', ['title' => 'Zz Tenants', 'access' => 'admin', 'channels' => ['screen'], 'columns' => [['field' => 'name', 'label' => 'Zz Name']]], 'list');
        writeScreenYaml('setup::tenant-detail', ['title' => 'Zz Tenant', 'access' => 'admin', 'channels' => ['screen'], 'fields' => [['field' => 'name', 'label' => 'Zz Name', 'required' => true]]], 'detail');
    }

    protected function writeSettingsScreen(): void
    {
        writeScreenYaml('setup::system-settings', [
            'title' => 'Zz Settings',
            'access' => 'admin',
            'channels' => ['screen'],
            'fields' => [
                ['field' => 'currency', 'label' => 'Zz Currency', 'type' => 'select', 'options' => ['picklist' => 'currencies'], 'required' => true],
                ['field' => 'locale', 'label' => 'Zz Locale', 'type' => 'select', 'options' => ['picklist' => 'formatLocales'], 'required' => true],
                ['field' => 'default_language', 'label' => 'Zz Language', 'type' => 'select', 'options' => ['picklist' => 'userLanguages'], 'required' => true],
            ],
        ], 'settings');
    }

    /** A setup collection of the suite (`zz-places`), so no test reads the fields of a shipped one. */
    protected function writePlacesCollection(): string
    {
        $path = appConfigsPath('setup/collections/zz-places.yml');

        file_put_contents($path, <<<'YAML'
            key: ZZ-PLACES
            title: Zz Place
            listTitle: Zz Places
            fields:
              - field: name
                label: Zz Name
                type: translatableText
                required: true
              - field: code
                label: Zz Code
                type: text
                required: true
            YAML);

        return $path;
    }
}
