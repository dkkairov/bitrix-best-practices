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

/**
 * Индекс поиска CRM ядро строит отложенно — фоновой задачей в конце хита (Application::terminate()).
 * У скрипта CLI конца хита нет: без сброса созданные элементы не находит поиск в полях-привязках.
 */
function portal_flush_search_index(): void
{
    $container = \Bitrix\Crm\Service\Container::getInstance();
    if (method_exists($container, 'getDeferredSearchIndexer')) {
        $container->getDeferredSearchIndexer()->flush();
    }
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

/** Опция полей карточки канбана (crm, kanban_select_more_v4_<тип>_<воронка>): общая — с суффиксом _common у пользователя 0. */
function portal_kanban_option(\Bitrix\Crm\Service\Factory $factory): string
{
    return 'kanban_select_more_v4_' . mb_strtolower(\CCrmOwnerType::ResolveName($factory->getEntityTypeId())) . '_'
        . portal_category($factory)->getId();
}

/** Личные настройки канбана: сколько сотрудников перекрывают общую (своё имя опции или своя копия _common). */
function portal_kanban_personal(string $option): int
{
    global $DB;
    $row = $DB->Query("SELECT COUNT(DISTINCT USER_ID) AS CNT FROM b_user_option WHERE CATEGORY = 'crm' AND USER_ID > 0 AND NAME IN ('"
        . $DB->ForSql($option) . "', '" . $DB->ForSql($option . '_common') . "')")->Fetch();
    return (int) ($row['CNT'] ?? 0);
}

/** PARENT_ID_<КОД родителя> (спецификация) → PARENT_ID_<entityTypeId> (портал); прочие имена — как есть. */
function portal_parent_field(string $name): string
{
    if (preg_match('/^PARENT_ID_([A-Z][A-Z0-9_]*)$/', $name, $m)) {
        return 'PARENT_ID_' . portal_type($m[1])->getEntityTypeId();
    }
    return $name;
}

/** PARENT_ID_<entityTypeId> (портал) → PARENT_ID_<КОД родителя>, если родитель — тип спецификации. */
function portal_parent_code(string $name, array $codeByEntityTypeId): string
{
    if (preg_match('/^PARENT_ID_(\d+)$/', $name, $m) && isset($codeByEntityTypeId[(int) $m[1]])) {
        return 'PARENT_ID_' . $codeByEntityTypeId[(int) $m[1]];
    }
    return $name;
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

// --- шаблоны БП и роботы (раздел bizproc, src/Bizproc.php) ------------------------------------------

/** Тип документа БП смарт-процесса: ['crm', класс документа, 'DYNAMIC_<entityTypeId>']. */
function portal_document_type(string $code): array
{
    if (!\Bitrix\Main\Loader::includeModule('bizproc')) {
        portal_fail('не подключается модуль bizproc');
    }
    return \CCrmBizProcHelper::ResolveDocumentType((int) portal_type($code)->getEntityTypeId());
}

/** Шаблоны дизайнера (без шаблонов роботов стадий) типа документа: ID → строка с деревом. */
function portal_templates(array $documentType): array
{
    $out = [];
    $rs = \CBPWorkflowTemplateLoader::GetList(['ID' => 'ASC'], ['DOCUMENT_TYPE' => $documentType], false, false,
        ['ID', 'NAME', 'DESCRIPTION', 'AUTO_EXECUTE', 'ACTIVE', 'SYSTEM_CODE', 'DOCUMENT_STATUS', 'TEMPLATE', 'PARAMETERS',
            'VARIABLES', 'CONSTANTS']);
    while ($row = $rs->Fetch()) {
        if ((string) $row['DOCUMENT_STATUS'] === '') {
            $out[(int) $row['ID']] = $row;
        }
    }
    return $out;
}

/**
 * Шаблон по коду спецификации: SYSTEM_CODE, впервые — по имени среди шаблонов без кода.
 * @return array{0: ?array, 1: string, 2: ?string} [строка, как найден (code|name), ошибка]
 */
function portal_template_find(array $documentType, string $code, string $name): array
{
    $byName = [];
    foreach (portal_templates($documentType) as $row) {
        if ((string) $row['SYSTEM_CODE'] === $code) {
            return [$row, 'code', null];
        }
        if ((string) $row['SYSTEM_CODE'] === '' && trim((string) $row['NAME']) === $name) {
            $byName[] = $row;
        }
    }
    if (count($byName) > 1) {
        return [null, 'name', "шаблон {$code}: на портале несколько шаблонов «{$name}» без кода (ID "
            . implode(', ', array_column($byName, 'ID')) . ') — оставьте один или задайте ему SYSTEM_CODE'];
    }
    return [$byName[0] ?? null, 'name', null];
}

/** Строка шаблона → вид состояния (сравнение в src/Bizproc.php). */
function portal_template_state(array $row, string $process, string $foundBy): array
{
    $arr = fn ($v) => is_array($v) ? $v : [];
    return ['id' => (int) $row['ID'], 'process' => $process, 'found_by' => $foundBy, 'name' => (string) $row['NAME'],
        'description' => (string) $row['DESCRIPTION'], 'auto_execute' => (int) $row['AUTO_EXECUTE'],
        'active' => $row['ACTIVE'] === 'Y', 'template' => $arr($row['TEMPLATE']), 'parameters' => $arr($row['PARAMETERS']),
        'variables' => $arr($row['VARIABLES']), 'constants' => $arr($row['CONSTANTS'])];
}

/**
 * Роботы стадии в виде Robot::toArray(). Условие (Condition) — строками mixedcondition из ветки шаблона
 * {object, field, operator, value, joiner}: toArray отдаёт его для формы (сотрудник «Имя [12]», случайные
 * activityNames), а сравнивать надо то, что хранится и исполняется (user_12, group_g5).
 */
function portal_robots(array $documentType, string $statusId): array
{
    $template = new \Bitrix\Bizproc\Automation\Engine\Template($documentType, $statusId);
    $tree = $template->getTemplate() ?? [];   // само дерево (TEMPLATE строки шаблона)
    return array_map(function ($robot) use ($tree) {
        $data = $robot->toArray();
        if (empty($data['Condition']['items'])) {
            unset($data['Condition']);
            return $data;
        }
        $branch = portal_activity_by_name($tree, (string) ($data['Condition']['activityNames']['Branch1'] ?? ''));
        $rows = [];
        foreach ($branch['Properties']['mixedcondition'] ?? [] as $row) {
            $rows[] = ['object' => (string) $row['object'], 'field' => (string) $row['field'], 'operator' => (string) $row['operator'],
                'value' => $row['value'], 'joiner' => (int) ($row['joiner'] ?? 0)];
        }
        foreach ($branch['Properties']['fieldcondition'] ?? [] as $row) {   // условие из дизайнера
            $rows[] = ['object' => 'Document', 'field' => (string) $row[0], 'operator' => (string) $row[1], 'value' => $row[2],
                'joiner' => (int) ($row[3] ?? 0)];
        }
        $data['Condition'] = $rows ?: $data['Condition'];
        return $data;
    }, $template->getRobots());
}

function portal_activity_by_name(array $nodes, string $name): ?array
{
    foreach ($nodes as $node) {
        if (($node['Name'] ?? null) === $name) {
            return $node;
        }
        $found = portal_activity_by_name($node['Children'] ?? [], $name);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

/** Цифровое рабочее место по коду раздела (адрес /page/<код>/). */
function portal_section_row(string $code): ?array
{
    return \Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable::getList(['filter' => ['=CODE' => $code],
        'select' => ['ID', 'TITLE', 'CODE', 'INTRANET_CUSTOM_SECTION_ID']])->fetch() ?: null;
}

/** Страницы (вкладки) раздела интранета: ID, SORT и тип CRM из SETTINGS «<entityTypeId>_list». */
function portal_section_pages(int $customSectionId): array
{
    if ($customSectionId <= 0 || !\Bitrix\Main\Loader::includeModule('intranet')) {
        return [];
    }
    $pages = [];
    foreach (\Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable::getList([
        // вкладки других модулей (d16.analytics и т. п.) — не типы CRM, порядок CLI их не трогает
        'filter' => ['=CUSTOM_SECTION_ID' => $customSectionId, '=MODULE_ID' => 'crm'],
        'select' => ['ID', 'SORT', 'SETTINGS']])->fetchAll() as $row) {
        $pages[] = ['id' => (int) $row['ID'], 'sort' => (int) $row['SORT'],
            'entity_type_id' => (int) \Bitrix\Crm\Integration\IntranetManager::getEntityTypeIdByPageSettings((string) $row['SETTINGS'])];
    }
    return $pages;
}

/** SORT вкладок места по entityTypeId типа. */
function portal_section_page_sorts(string $code): array
{
    $row = portal_section_row($code);
    return $row ? array_column(portal_section_pages((int) $row['INTRANET_CUSTOM_SECTION_ID']), 'sort', 'entity_type_id') : [];
}
