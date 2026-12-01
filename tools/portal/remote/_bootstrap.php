<?php
// Общая часть скриптов на сервере портала: проверка пользователя, ядро, помощники.
// Склеивается со словарём src/Model.php и скриптом в один поток (src/Transport.php): без namespace, use,
// declare; совместимо с PHP 8.2. Консольный запуск — по рецепту recipe-cli-script-bootstrap.

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    portal_out(['error' => 'запуск от root запрещён: кэш ядра станет чужим веб-серверу (antipattern-cli-php-as-root)']);
    exit(0);
}
$portalRoot = rtrim((string) ($GLOBALS['PORTAL_INPUT']['root'] ?? ''), '/');
if ($portalRoot === '' || !is_file($portalRoot . '/bitrix/modules/main/include/prolog_before.php')) {
    portal_out(['error' => "не найден портал в «{$portalRoot}» — проверьте PORTAL_ROOT"]);
    exit(0);
}
$_SERVER['DOCUMENT_ROOT'] = $portalRoot;
$DOCUMENT_ROOT = $portalRoot;
define('NO_KEEP_STATISTIC', true);
define('STOP_STATISTICS', true);
define('NO_AGENT_STATISTIC', 'Y');
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('DisableEventsCheck', true);
define('NO_AGENT_CHECK', true);
require $portalRoot . '/bitrix/modules/main/include/prolog_before.php';
@set_time_limit(0);
@ignore_user_abort(true);
foreach (['crm', 'currency', 'ui'] as $portalModule) {
    if (!\Bitrix\Main\Loader::includeModule($portalModule)) {
        portal_fail("не подключается модуль {$portalModule}");
    }
}
// Изменения пишутся от имени администратора портала (автор типа, полей) — первый активный из группы 1
$portalAdminId = 0;
$portalRs = \CUser::GetList('ID', 'asc', ['ACTIVE' => 'Y', 'GROUPS_ID' => [1]], ['FIELDS' => ['ID']]);
if ($portalRow = $portalRs->Fetch()) {
    $portalAdminId = (int) $portalRow['ID'];
    $GLOBALS['USER']->Authorize($portalAdminId);
}

function portal_out(array $data): void
{
    // Маркеры — те же, что Transport::MARK_BEGIN/MARK_END (класс Transport на сервер не уходит)
    echo PHP_EOL . '@@PORTAL-JSON@@' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        . '@@PORTAL-END@@' . PHP_EOL;
}

function portal_fail(string $message): never
{
    portal_out(['error' => $message]);
    exit(0);
}

function portal_input(string $key, mixed $default = null): mixed
{
    return $GLOBALS['PORTAL_INPUT'][$key] ?? $default;
}

function portal_errors(mixed $result): string
{
    if ($result instanceof \Bitrix\Main\Result) {
        return implode('; ', $result->getErrorMessages());
    }
    $ex = $GLOBALS['APPLICATION']->GetException();
    return $ex ? $ex->GetString() : 'ошибка без описания';
}

/** Смарт-процессы с символьным кодом: код → объект типа. */
function portal_types(): array
{
    $class = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypeDataClass();
    $out = [];
    foreach ($class::getList(['order' => ['ID' => 'ASC']])->fetchCollection() as $type) {
        $code = (string) $type->getCode();
        if ($code !== '' && preg_match(PortalModel::CODE_PATTERN, $code)) {
            $out[$code] = $type;
        }
    }
    return $out;
}

function portal_type(string $code): \Bitrix\Main\ORM\Objectify\EntityObject
{
    $class = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypeDataClass();
    return $class::getList(['filter' => ['=CODE' => $code]])->fetchObject()
        ?: portal_fail("нет смарт-процесса с кодом {$code}");
}

function portal_factory(string $code): \Bitrix\Crm\Service\Factory
{
    return \Bitrix\Crm\Service\Container::getInstance()->getFactory((int) portal_type($code)->getEntityTypeId())
        ?? portal_fail("нет фабрики смарт-процесса {$code}");
}

/** Воронка по умолчанию: CLI работает только с ней (спецификация запрещает categories). */
function portal_category(\Bitrix\Crm\Service\Factory $factory): \Bitrix\Crm\Category\Entity\Category
{
    return $factory->createDefaultCategoryIfNotExist();
}

function portal_stage_prefix(\Bitrix\Crm\Service\Factory $factory, int $categoryId): string
{
    return 'DT' . $factory->getEntityTypeId() . '_' . $categoryId . ':';
}

/** Уровни ролей CRM: слово спецификации ↔ буква ATTR (константы BX_CRM_PERM_*). */
function portal_levels(): array
{
    return ['none' => BX_CRM_PERM_NONE, 'self' => BX_CRM_PERM_SELF, 'department' => BX_CRM_PERM_DEPARTMENT,
        'subdepartments' => BX_CRM_PERM_SUBDEPARTMENT, 'open' => BX_CRM_PERM_OPEN, 'all' => BX_CRM_PERM_ALL];
}

/** Группы пользователей с символьным кодом: код → [id, name, description]. */
function portal_groups(): array
{
    $out = [];
    $rs = \CGroup::GetList('id', 'asc', []);
    while ($g = $rs->Fetch()) {
        $code = (string) $g['STRING_ID'];
        if ($code !== '' && preg_match(PortalModel::GROUP_REF_PATTERN, $code)) {
            $out[$code] = ['id' => (int) $g['ID'], 'name' => (string) $g['NAME'], 'description' => (string) $g['DESCRIPTION']];
        }
    }
    return $out;
}

/** Сущность прав CRM смарт-процесса (воронка по умолчанию) → код типа и префикс его стадий. */
function portal_permission_entities(array $types): array
{
    $out = [];
    foreach ($types as $code => $type) {
        $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory((int) $type->getEntityTypeId());
        $category = $factory?->getDefaultCategory();
        if (!$factory || !$category) {
            continue;
        }
        $entity = \Bitrix\Crm\Service\UserPermissions::getPermissionEntityType($factory->getEntityTypeId(), $category->getId());
        $out[$entity] = ['code' => $code, 'prefix' => portal_stage_prefix($factory, $category->getId())];
    }
    return $out;
}
