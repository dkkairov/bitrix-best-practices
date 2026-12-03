<?php
// Проверка портала перед первым apply — только чтение. Факты, от которых зависит выкладка спецификации:
// версии, цифровые рабочие места в лицензии, базовая валюта и данные в других валютах, роли штатных групп
// (роль-администратор у «Сотрудников» отключает роли спецификации), что уже есть (типы, места, модули d16, /local),
// cron для агентов. Вход: groups — символьные коды групп, чьи роли CRM показать (по умолчанию EMPLOYEES_s1).

$report = ['versions' => [], 'license' => [], 'currency' => [], 'groups' => [], 'existing' => [], 'agents' => []];

// 1. Версии
$report['versions'] = ['php' => PHP_VERSION, 'main' => defined('SM_VERSION') ? SM_VERSION : ''];
foreach (['crm', 'intranet', 'bizproc', 'currency', 'ui'] as $module) {
    $report['versions'][$module] = (string) \Bitrix\Main\ModuleManager::getVersion($module);
}

// 2. Лицензия: цифровые рабочие места (без них раздел sections не применится)
\Bitrix\Main\Loader::includeModule('intranet');
$report['license']['custom_sections'] = class_exists(\Bitrix\Crm\Integration\IntranetManager::class)
    && \Bitrix\Crm\Integration\IntranetManager::isCustomSectionsAvailable();
$report['license']['active_users'] = (int) \Bitrix\Main\UserTable::getCount(['=ACTIVE' => 'Y', '=IS_REAL_USER' => 'Y']);

// 3. Валюты: смена базовой пересчитает суммы в учётной валюте у элементов в других валютах
$report['currency']['base'] = (string) \CCrmCurrency::GetBaseCurrencyID();
$report['currency']['list'] = array_keys(\Bitrix\Currency\CurrencyManager::getCurrencyList());
$report['currency']['deals_by_currency'] = [];
foreach (\Bitrix\Crm\DealTable::getList(['select' => ['CURRENCY_ID', new \Bitrix\Main\Entity\ExpressionField('CNT', 'COUNT(*)')],
    'group' => ['CURRENCY_ID']])->fetchAll() as $row) {
    $report['currency']['deals_by_currency'][(string) $row['CURRENCY_ID']] = (int) $row['CNT'];
}
$report['currency']['leads'] = (int) \Bitrix\Crm\LeadTable::getCount();

// 4. Роли CRM у групп (все группы ролей: CRM, рабочие места, формы…) и состав групп
$codes = (array) portal_input('groups', ['EMPLOYEES_s1']);
$roleRows = \Bitrix\Crm\Security\Role\Model\RoleTable::getList(['select' => ['ID', 'NAME', 'CODE', 'GROUP_CODE']])->fetchAll();
$roles = array_column($roleRows, null, 'ID');
foreach (portal_groups() as $code => $group) {
    if (!in_array($code, $codes, true) && !str_starts_with($code, 'D16_')) {
        continue;
    }
    $assigned = [];
    foreach (\Bitrix\Crm\Security\Role\Model\RoleRelationTable::getList(['filter' => ['=RELATION' => 'G' . $group['id']],
        'select' => ['ROLE_ID']])->fetchAll() as $rel) {
        $role = $roles[(int) $rel['ROLE_ID']] ?? null;
        if ($role) {
            $assigned[] = trim(($role['CODE'] ?: '#' . $role['ID']) . ' «' . $role['NAME'] . '»'
                . ($role['GROUP_CODE'] ? " [{$role['GROUP_CODE']}]" : ''));
        }
    }
    $report['groups'][$code] = ['name' => $group['name'], 'members' => count((array) \CGroup::GetGroupUser($group['id'])),
        'crm_roles' => $assigned];
}

// 5. Что уже есть на портале
$typeClass = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypeDataClass();
foreach ($typeClass::getList(['select' => ['ENTITY_TYPE_ID', 'CODE', 'TITLE', 'CUSTOM_SECTION_ID']])->fetchAll() as $row) {
    $report['existing']['smart_processes'][] = trim(($row['CODE'] ?: '—') . ' «' . $row['TITLE'] . '»'
        . ($row['CUSTOM_SECTION_ID'] ? " (место #{$row['CUSTOM_SECTION_ID']})" : ''));
}
foreach (\Bitrix\Crm\Service\Container::getInstance()->getAutomatedSolutionManager()->getExistingAutomatedSolutions() as $s) {
    $report['existing']['sections'][] = "{$s['CODE']} «{$s['TITLE']}» #{$s['ID']}";
}
foreach (\Bitrix\Main\ModuleManager::getInstalledModules() as $id => $module) {
    if (str_starts_with((string) $id, 'd16.')) {
        $report['existing']['d16_modules'][] = $id . ' ' . \Bitrix\Main\ModuleManager::getVersion($id);
    }
}
$local = $_SERVER['DOCUMENT_ROOT'] . '/local';
$report['existing']['local'] = is_dir($local) ? array_values(array_diff(scandir($local) ?: [], ['.', '..'])) : null;
$report['existing']['local_modules'] = is_dir("{$local}/modules")
    ? array_values(array_diff(scandir("{$local}/modules") ?: [], ['.', '..'])) : [];
// /local бывает ссылкой на папку внутри клона (…/repo/local) — .git ищем вверх от реального пути
$report['existing']['local_is_git'] = false;
for ($dir = realpath($local) ?: $local; $dir !== dirname($dir); $dir = dirname($dir)) {
    if (file_exists("{$dir}/.git")) {
        $report['existing']['local_is_git'] = true;
        break;
    }
}

// 6. Агенты: d16.rates и напоминания БП работают агентами — на cron надёжнее, чем на хитах
$report['agents'] = [
    'crontab_support' => defined('BX_CRONTAB_SUPPORT') && BX_CRONTAB_SUPPORT === true,
    'agents_use_crontab' => \Bitrix\Main\Config\Option::get('main', 'agents_use_crontab', 'N'),
    'check_agents' => \Bitrix\Main\Config\Option::get('main', 'check_agents', 'Y'),
];

portal_out($report);
