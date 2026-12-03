<?php
// Установка модулей d16.* из /local/modules: только неустановленные, по списку. Вход: modules — коды модулей,
// confirm — ставить (иначе только отчёт). Модуль без папки в /local/modules — ошибка: код выкладывается раньше.

$out = ['installed' => [], 'to_install' => [], 'missing' => [], 'done' => [], 'failed' => null];
foreach ((array) portal_input('modules', []) as $module) {
    $module = (string) $module;
    if (\Bitrix\Main\ModuleManager::isModuleInstalled($module)) {
        $out['installed'][] = $module . ' ' . \Bitrix\Main\ModuleManager::getVersion($module);
    } elseif (!is_file($_SERVER['DOCUMENT_ROOT'] . "/local/modules/{$module}/install/index.php")) {
        $out['missing'][] = $module;
    } else {
        $out['to_install'][] = $module;
    }
}
if (portal_input('confirm', false) && !$out['missing']) {
    foreach ($out['to_install'] as $module) {
        $object = \CModule::CreateModuleObject($module);
        $ok = $object && $object->DoInstall() !== false && \Bitrix\Main\ModuleManager::isModuleInstalled($module);
        if (!$ok) {
            $exception = $GLOBALS['APPLICATION']->GetException();
            $out['failed'] = ['module' => $module, 'message' => $exception ? $exception->GetString() : 'DoInstall не установил модуль'];
            break;
        }
        $out['done'][] = $module . ' ' . \Bitrix\Main\ModuleManager::getVersion($module);
    }
}
portal_out($out);
