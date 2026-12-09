<?php
// Живое состояние портала в каноническом виде спецификации (src/Spec.php) — только чтение.
// Вход: modules — список модулей d16.* для опций (null — все установленные d16.*).
// Сверх спецификации: items у стадий, members у групп, settings у полей, unmanaged — что CLI не видит.

$state = ['groups' => [], 'smart_processes' => [], 'sections' => [], 'crm_roles' => [], 'section_roles' => [], 'modules' => [],
    'unmanaged' => []];
// лицензия: обязательность по стадиям (атрибуты полей ядра) — getAttributeConfigRestriction
$state['meta'] = ['attribute_config' => \Bitrix\Crm\Attribute\FieldAttributeManager::isPhaseDependent(),
    'field_visibility' => \Bitrix\Crm\UserField\Visibility\VisibilityManager::isEnabled()];
$groupCodeById = array_flip(array_map(fn ($g) => $g['id'], portal_groups()));

// 1. Валюты
$state['currencies'] = [
    'base' => (string) \CCrmCurrency::GetBaseCurrencyID() ?: null,
    'list' => array_keys(\Bitrix\Currency\CurrencyManager::getCurrencyList()),
];
sort($state['currencies']['list']);
// форматы сумм по языкам — plan находит «#VALUE#» (PortalModel::currencyFormat)
$state['currencies']['formats'] = [];
$portalRs = \Bitrix\Currency\CurrencyLangTable::getList(['select' => ['CURRENCY', 'LID', 'FORMAT_STRING']]);
while ($portalRow = $portalRs->fetch()) {
    $state['currencies']['formats'][$portalRow['CURRENCY']][$portalRow['LID']] = (string) $portalRow['FORMAT_STRING'];
}

// 2. Группы
foreach (portal_groups() as $code => $group) {
    $state['groups'][$code] = ['name' => $group['name'], 'description' => $group['description'],
        'members' => count((array) \CGroup::GetGroupUser($group['id'])), 'id' => $group['id']];
}
ksort($state['groups']);

// 3. Цифровые рабочие места (код раздела → название, типы) и смарт-процессы
$sectionById = [];
foreach (\Bitrix\Crm\Service\Container::getInstance()->getAutomatedSolutionManager()->getExistingAutomatedSolutions() as $solution) {
    $sectionById[(int) $solution['ID']] = (string) $solution['CODE'];
    $state['sections'][(string) $solution['CODE']] = ['title' => (string) $solution['TITLE'], 'types' => [],
        'id' => (int) $solution['ID']];
}
$types = portal_types();
$typeClass = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypeDataClass();
foreach ($typeClass::getList(['select' => ['ID', 'TITLE', 'CODE']])->fetchAll() as $row) {
    if (!in_array((string) $row['CODE'], array_keys($types), true)) {
        $state['unmanaged'][] = "смарт-процесс «{$row['TITLE']}» без символьного кода (CODE) — CLI его не видит";
    }
}
$codeByEntityTypeId = [];
foreach ($types as $code => $type) {
    $codeByEntityTypeId[(int) $type->getEntityTypeId()] = $code;
}
foreach ($types as $code => $type) {
    $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory((int) $type->getEntityTypeId());
    $features = [];
    foreach (PortalModel::FEATURES as $key => $column) {
        $features[$key] = (bool) $type->get($column);
    }
    ksort($features);

    // стадии воронки по умолчанию, по порядку SORT
    $stages = [];
    $category = $factory->getDefaultCategory();
    if ($category) {
        $prefix = portal_stage_prefix($factory, $category->getId());
        $list = iterator_to_array($factory->getStages($category->getId()));
        usort($list, fn ($a, $b) => [$a->getSort(), $a->getId()] <=> [$b->getSort(), $b->getId()]);
        foreach ($list as $stage) {
            $statusId = (string) $stage->getStatusId();
            $semantics = (string) $stage->getSemantics();
            $stages[] = [
                'code' => str_starts_with($statusId, $prefix) ? substr($statusId, strlen($prefix)) : $statusId,
                'name' => (string) $stage->getName(),
                'semantics' => $semantics === \Bitrix\Crm\PhaseSemantics::SUCCESS ? 'success'
                    : ($semantics === \Bitrix\Crm\PhaseSemantics::FAILURE ? 'fail' : 'process'),
                'color' => strtoupper((string) $stage->getColor()),
                'items' => (int) $factory->getItemsCount(['=STAGE_ID' => $statusId]),
            ];
        }
    }

    // обязательность своих полей со стадии: атрибут REQUIRED группы PIPELINE, один диапазон «стадия → успех»
    $requiredFrom = [];
    if ($category) {
        $successStage = '';
        foreach ($stages as $stage) {
            $successStage = $stage['semantics'] === 'success' ? $stage['code'] : $successStage;
        }
        $scope = \Bitrix\Crm\Attribute\FieldAttributeManager::getEntityScopeByCategory($category->getId());
        foreach (\Bitrix\Crm\Attribute\FieldAttributeManager::getEntityConfigurations($factory->getEntityTypeId(), $scope)
                 as $name => $configs) {
            if (!str_starts_with((string) $name, 'UF_')) {
                continue;
            }
            foreach ($configs as $config) {
                if ((int) $config['typeId'] !== \Bitrix\Crm\Attribute\FieldAttributeType::REQUIRED) {
                    continue;
                }
                $groups = $config['groups'];
                $items = $groups[0]['items'] ?? [];
                $start = (string) ($items[0]['startPhaseId'] ?? '');
                $finish = (string) ($items[0]['finishPhaseId'] ?? '');
                if (count($groups) === 1 && count($items) === 1
                    && (int) $groups[0]['phaseGroupTypeId'] === \Bitrix\Crm\Attribute\FieldAttributePhaseGroupType::PIPELINE
                    && str_starts_with($start, $prefix) && $finish === $prefix . $successStage) {
                    $requiredFrom[(string) $name] = substr($start, strlen($prefix));
                } else {
                    $state['unmanaged'][] = "{$code}: поле {$name} обязательно на стадиях не по схеме «со стадии до успеха»"
                        . ' — CLI это не ведёт';
                }
            }
        }
    }

    // видимость полей (VisibilityManager): коды доступа G<id> → group:<STRING_ID>; иные коды CLI не ведёт.
    // VALUE = 1 — «разрешено» (UserFieldPermissionTable::PERMISSION_ALLOWED, константа приватная)
    $visibleTo = [];
    foreach (\Bitrix\Main\UserField\Access\Permission\UserFieldPermissionTable::getList([
        'select' => ['FIELD_NAME' => 'USER_FIELD.FIELD_NAME', 'ACCESS_CODE'],
        'filter' => ['=ENTITY_TYPE_ID' => $factory->getEntityTypeId(),
            '=PERMISSION_ID' => \Bitrix\Main\UserField\Access\Permission\PermissionDictionary::USER_FIELD_VIEW, '=VALUE' => 1],
    ])->fetchAll() as $row) {
        $access = (string) $row['ACCESS_CODE'];
        $group = preg_match('/^G(\d+)$/', $access, $m) ? ($groupCodeById[(int) $m[1]] ?? null) : null;
        if ($group === null) {
            $state['unmanaged'][] = "{$code}: поле {$row['FIELD_NAME']} видно коду доступа {$access} (не группа с символьным кодом)"
                . ' — CLI его не ведёт';
            continue;
        }
        $visibleTo[(string) $row['FIELD_NAME']][] = 'group:' . $group;
    }

    // пользовательские поля: код — суффикс UF_CRM_<ID типа>_
    $fields = [];
    $ufPrefix = 'UF_CRM_' . $type->getId() . '_';
    $rs = \CUserTypeEntity::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['ENTITY_ID' => $factory->getUserFieldEntityId(), 'LANG' => 'ru']);
    while ($uf = $rs->Fetch()) {
        $name = (string) $uf['FIELD_NAME'];
        if (!str_starts_with($name, $ufPrefix)) {
            $state['unmanaged'][] = "{$code}: поле {$name} названо не по схеме {$ufPrefix}<КОД> — CLI его не видит";
            continue;
        }
        $settings = is_array($uf['SETTINGS']) ? $uf['SETTINGS'] : [];
        $field = ['label' => (string) $uf['EDIT_FORM_LABEL'], 'type' => (string) $uf['USER_TYPE_ID'],
            'required' => $uf['MANDATORY'] === 'Y', 'multiple' => $uf['MULTIPLE'] === 'Y'];
        if ($uf['USER_TYPE_ID'] === 'crm') {
            $link = [];
            foreach ($settings as $key => $on) {
                if ($on !== 'Y') {
                    continue;
                }
                if (preg_match('/^DYNAMIC_(\d+)$/', (string) $key, $m)) {
                    $link[] = $codeByEntityTypeId[(int) $m[1]] ?? (string) $key;
                } else {
                    $link[] = (string) $key;
                }
            }
            sort($link);
            $field['link'] = $link;
        }
        if ($uf['USER_TYPE_ID'] === 'enumeration') {
            $field['items'] = [];
            $enums = \CUserFieldEnum::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['USER_FIELD_ID' => $uf['ID']]);
            while ($enum = $enums->Fetch()) {
                $field['items'][] = ['code' => (string) $enum['XML_ID'], 'value' => (string) $enum['VALUE']];
            }
        }
        ksort($settings);
        $field['settings'] = $settings;
        if (isset($requiredFrom[$name])) {
            $field['required_from'] = $requiredFrom[$name];
        }
        if (isset($visibleTo[$name])) {
            $field['visible_to'] = array_values(array_unique($visibleTo[$name]));
            sort($field['visible_to']);
        }
        $fields[substr($name, strlen($ufPrefix))] = $field;
    }
    ksort($fields);

    // карточка: общая настройка (scope C) воронки по умолчанию
    $card = null;
    if ($category) {
        $config = new \Bitrix\Crm\Entity\EntityEditorConfig($factory->getEntityTypeId(), $portalAdminId,
            \Bitrix\Crm\Entity\EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => $category->getId()]);
        $sections = $config->get();
        if (is_array($sections)) {
            $card = [];
            foreach ($sections as $section) {
                $names = $hidden = $titles = [];
                foreach ((array) ($section['elements'] ?? []) as $element) {
                    $name = portal_parent_code((string) ($element['name'] ?? ''), $codeByEntityTypeId);
                    $name = str_starts_with($name, $ufPrefix) ? substr($name, strlen($ufPrefix)) : $name;
                    $names[] = $name;
                    // optionFlags: 1 — «показывать всегда», 0 или нет флага — пустое скрыто в просмотре
                    if ((int) ($element['optionFlags'] ?? 0) !== 1) {
                        $hidden[] = $name;
                    }
                    // своё название поля в карточке (настройка «Переименовать» у поля)
                    if (is_string($element['title'] ?? null) && trim($element['title']) !== '') {
                        $titles[$name] = trim($element['title']);
                    }
                }
                $card[] = ['block' => (string) ($section['name'] ?? ''), 'title' => (string) ($section['title'] ?? ''),
                    'fields' => $names, 'hidden_when_empty' => $hidden, 'titles' => $titles];
            }
        }
    }

    // обязательные системные поля: атрибут REQUIRED «на всех стадиях» воронки по умолчанию (UF — через MANDATORY)
    $requiredSystem = [];
    if ($category) {
        $scope = \Bitrix\Crm\Attribute\FieldAttributeManager::getEntityScopeByCategory($category->getId());
        foreach (\Bitrix\Crm\Attribute\FieldAttributeManager::getEntityConfigurations($factory->getEntityTypeId(), $scope)
                 as $name => $configs) {
            if (str_starts_with((string) $name, 'UF_')) {
                continue;
            }
            foreach ($configs as $config) {
                if ((int) $config['typeId'] !== \Bitrix\Crm\Attribute\FieldAttributeType::REQUIRED) {
                    continue;
                }
                $groups = array_column($config['groups'], 'phaseGroupTypeId');
                if (in_array(\Bitrix\Crm\Attribute\FieldAttributePhaseGroupType::ALL, array_map('intval', $groups), true)) {
                    $requiredSystem[] = portal_parent_code((string) $name, $codeByEntityTypeId);
                } else {
                    $state['unmanaged'][] = "{$code}: поле {$name} обязательно только на части стадий — CLI это не ведёт";
                }
            }
        }
    }
    sort($requiredSystem);

    // поля карточки канбана: общая настройка «для всех»; null — не задана (у всех поля по умолчанию)
    $kanban = null;
    $kanbanPersonal = 0;
    if ($category) {
        $option = portal_kanban_option($factory);
        $value = \CUserOptions::GetOption('crm', $option . '_common', null, 0);
        if (is_array($value) && $value) {
            $kanban = [];
            foreach (array_keys($value) as $name) {
                $name = portal_parent_code((string) $name, $codeByEntityTypeId);
                $kanban[] = str_starts_with($name, $ufPrefix) ? substr($name, strlen($ufPrefix)) : $name;
            }
        }
        $kanbanPersonal = portal_kanban_personal($option);
    }

    // связи с родителями из спецификации («Связи → Привязка к элементам CRM»); штатные (predefined) — не наши
    $parents = [];
    foreach (\Bitrix\Crm\Service\Container::getInstance()->getRelationManager()->getParentRelations($factory->getEntityTypeId())
             as $relation) {
        $settings = $relation->getSettings();
        if ($settings->isPredefined() || !$settings->isBinding()) {
            continue;
        }
        $parent = $codeByEntityTypeId[$relation->getParentEntityTypeId()] ?? null;
        if ($parent === null) {
            $state['unmanaged'][] = "{$code}: связь с типом {$relation->getParentEntityTypeId()} не из спецификации — CLI её не ведёт";
            continue;
        }
        $parents[$parent] = ['children_tab' => $settings->isChildrenListEnabled()];
    }
    ksort($parents);

    $section = $sectionById[(int) $type->getCustomSectionId()] ?? null;
    if ($section !== null) {
        $state['sections'][$section]['types'][] = $code;
    }

    // «Клиент» в карточке: опция общей настройки редактора; null — не задана (ядро: контакт и компания)
    $clientLayout = null;
    if ($category) {
        $config = new \Bitrix\Crm\Entity\EntityEditorConfig($factory->getEntityTypeId(), $portalAdminId,
            \Bitrix\Crm\Entity\EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => $category->getId()]);
        $opts = \CUserOptions::GetOption('crm.entity.editor', $config->getConfigId() . '_common_opts', [], 0);
        $clientLayout = array_search((int) (is_array($opts) ? ($opts['client_layout'] ?? 0) : 0), PortalModel::CLIENT_LAYOUT_IDS, true) ?: null;
    }

    $state['smart_processes'][$code] = ['title' => (string) $type->getTitle(), 'features' => $features,
        'stages' => $stages, 'fields' => $fields, 'card' => $card, 'required_system' => $requiredSystem,
        'section' => $section, 'parents' => $parents, 'kanban' => $kanban, 'kanban_personal' => $kanbanPersonal,
        'client_layout' => $clientLayout,
        // служебное: ID для снимка сборщика шаблонов (src/Bizproc.php), в спецификацию не выгружается
        'ids' => ['entity_type_id' => (int) $type->getEntityTypeId(), 'type_id' => (int) $type->getId(),
            'stage_prefix' => $category ? portal_stage_prefix($factory, $category->getId()) : '']];
}
ksort($state['smart_processes']);
// типы места — в порядке вкладок (SORT страниц раздела интранета), при равном SORT — по коду
foreach ($state['sections'] as $section => $info) {
    $sort = portal_section_page_sorts($section);
    $order = [];
    foreach ($info['types'] as $code) {
        $order[$code] = [$sort[$state['smart_processes'][$code]['ids']['entity_type_id']] ?? PHP_INT_MAX, $code];
    }
    uasort($order, fn ($a, $b) => $a <=> $b);
    $state['sections'][$section]['types'] = array_keys($order);
}
ksort($state['sections']);

// 4. Роли с символьным кодом: CRM (GROUP_CODE пуст) и рабочих мест (AUTOMATED_SOLUTION_<ID>); участники и права.
// Роли других групп (формы, виджеты, список рабочих мест…) CLI не ведёт.
$groupsById = [];
foreach (portal_groups() as $code => $group) {
    $groupsById[$group['id']] = $code;
}
$entities = portal_permission_entities($types);
$levels = array_flip(portal_levels());
$known = array_merge(PortalModel::ATTR_PERMS, [PortalModel::TRANSITION]);
$roles = \Bitrix\Crm\Security\Role\Model\RoleTable::getList(['select' => ['ID', 'NAME', 'CODE', 'GROUP_CODE']])->fetchAll();
foreach ($roles as $role) {
    $code = (string) $role['CODE'];
    if ($code === '' || !preg_match(PortalModel::CODE_PATTERN, $code)) {
        continue;
    }
    $groupCode = (string) $role['GROUP_CODE'];
    $section = null;
    if ($groupCode !== '') {
        $solutionId = str_starts_with($groupCode, PortalModel::SECTION_ROLE_GROUP_PREFIX)
            ? (int) substr($groupCode, strlen(PortalModel::SECTION_ROLE_GROUP_PREFIX)) : 0;
        $section = $sectionById[$solutionId] ?? null;
        if ($section === null) {
            continue;
        }
    }
    $members = [];
    foreach (\Bitrix\Crm\Security\Role\Model\RoleRelationTable::getList(['filter' => ['=ROLE_ID' => $role['ID']],
        'select' => ['RELATION']])->fetchAll() as $rel) {
        $relation = (string) $rel['RELATION'];
        $members[] = preg_match('/^G(\d+)$/', $relation, $m) && isset($groupsById[(int) $m[1]])
            ? 'group:' . $groupsById[(int) $m[1]] : 'raw:' . $relation;
    }
    sort($members);
    $permissions = [];
    $other = [];
    foreach (\Bitrix\Crm\Security\Role\Model\RolePermissionTable::getList(['filter' => ['=ROLE_ID' => $role['ID']],
        'select' => ['ENTITY', 'FIELD', 'FIELD_VALUE', 'PERM_TYPE', 'ATTR', 'SETTINGS']])->fetchAll() as $row) {
        $perm = (string) $row['PERM_TYPE'];
        if (!in_array($perm, $known, true)) {
            $other[$perm] = true;
            continue;
        }
        $entity = (string) $row['ENTITY'];
        $prefix = $entities[$entity]['prefix'] ?? '';
        $key = $entities[$entity]['code'] ?? $entity;
        $toCode = fn (string $stage) => $prefix !== '' && str_starts_with($stage, $prefix) ? substr($stage, strlen($prefix)) : $stage;
        if ($perm === PortalModel::TRANSITION) {
            $settings = array_values(array_map('strval', (array) ($row['SETTINGS'] ?? [])));
            $words = array_flip(PortalModel::TRANSITION_WORDS);
            $value = null;
            foreach ($settings as $setting) {
                if (isset($words[$setting])) {
                    $value = $words[$setting];
                }
            }
            if ($value === null) {
                $value = array_map($toCode, $settings);
                sort($value);
            }
        } else {
            $value = $levels[trim((string) $row['ATTR'])] ?? 'none';
        }
        if ((string) $row['FIELD'] === '-') {
            $permissions[$key][$perm]['default'] = $value;
        } else {
            $permissions[$key][$perm]['stages'][$toCode((string) $row['FIELD_VALUE'])] = $value;
        }
    }
    $where = $section === null ? '' : " (место {$section})";
    if ($other) {
        $state['unmanaged'][] = "роль {$code}{$where}: права " . implode(', ', array_keys($other)) . ' вне спецификации — apply их сохраняет';
    }
    $entry = ['name' => (string) $role['NAME'], 'members' => $members, 'permissions' => $permissions];
    if ($section === null) {
        $state['crm_roles'][$code] = $entry;
    } else {
        $state['section_roles'][$section][$code] = $entry;
    }
}
ksort($state['crm_roles']);
foreach ($state['section_roles'] as $section => $sectionRoles) {
    ksort($state['section_roles'][$section]);
}

// 5. Опции модулей d16.*
$modules = portal_input('modules');
if (!is_array($modules)) {
    $modules = array_values(array_filter(array_keys(\Bitrix\Main\ModuleManager::getInstalledModules()),
        fn ($m) => str_starts_with((string) $m, 'd16.')));
}
foreach ($modules as $module) {
    $installed = \Bitrix\Main\ModuleManager::isModuleInstalled($module);
    $options = $installed ? \Bitrix\Main\Config\Option::getForModule($module) : [];
    ksort($options);
    $state['modules'][$module] = ['installed' => $installed, 'options' => array_map('strval', $options)];
}

// Реквизиты CRM: страна по умолчанию, шаблоны (страна, активность, сколько реквизитов), штатные шаблоны ядра по странам
$state['requisites'] = ['country' => (string) GetCountryCodeById((int) \Bitrix\Main\Config\Option::get('crm',
    'crm_requisite_preset_country_id', 0)), 'fixed' => [], 'presets' => []];
foreach (\Bitrix\Crm\EntityRequisite::getFixedPresetList() as $fixed) {
    $state['requisites']['fixed'][(string) GetCountryCodeById((int) $fixed['COUNTRY_ID'])][] = (string) $fixed['XML_ID'];
}
$presetRows = \Bitrix\Crm\EntityPreset::getSingleInstance()->getList(['order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
    'filter' => ['=ENTITY_TYPE_ID' => \Bitrix\Crm\EntityPreset::Requisite], 'select' => ['ID', 'NAME', 'XML_ID', 'COUNTRY_ID', 'ACTIVE', 'SETTINGS']]);
while ($preset = $presetRows->fetch()) {
    // поля шаблона по порядку формы (SORT)
    $settings = is_string($preset['SETTINGS']) ? unserialize($preset['SETTINGS'], ['allowed_classes' => false]) : $preset['SETTINGS'];
    $presetFields = is_array($settings['FIELDS'] ?? null) ? $settings['FIELDS'] : [];
    usort($presetFields, fn ($a, $b) => [(int) ($a['SORT'] ?? 0), (int) ($a['ID'] ?? 0)] <=> [(int) ($b['SORT'] ?? 0), (int) ($b['ID'] ?? 0)]);
    $state['requisites']['presets'][] = ['xml_id' => (string) $preset['XML_ID'], 'name' => (string) $preset['NAME'],
        'country' => (string) GetCountryCodeById((int) $preset['COUNTRY_ID']), 'active' => $preset['ACTIVE'] === 'Y',
        'used' => (int) \Bitrix\Crm\RequisiteTable::getCount(['=PRESET_ID' => (int) $preset['ID']]),
        'fields' => array_values(array_map(fn ($f) => (string) ($f['FIELD_NAME'] ?? ''), $presetFields))];
}

// 6. Шаблоны БП и роботы стадий (раздел bizproc): только по запросу — templates {код: {process, name}},
// robots {процесс: [стадии]}, all — все шаблоны с кодом и все непустые роботы (pull без спецификации)
$bpInput = portal_input('bizproc');
if (is_array($bpInput)) {
    $bp = ['templates' => [], 'robots' => [], 'document_fields' => [], 'template_ids' => [], 'errors' => []];
    $documentService = \CBPRuntime::GetRuntime(true)->getDocumentService();
    $all = !empty($bpInput['all']);
    foreach ($types as $code => $type) {
        $documentType = portal_document_type($code);
        $bp['document_fields'][$code] = $documentService->GetDocumentFields($documentType);
        foreach (portal_templates($documentType) as $id => $row) {
            $system = (string) $row['SYSTEM_CODE'];
            if ($system !== '' && preg_match(PortalModel::CODE_PATTERN, $system)) {
                $bp['template_ids'][$system] = $id;
                if ($all) {
                    $bp['templates'][$system] = portal_template_state($row, $code, 'code');
                }
            }
        }
        if ($all && ($state['smart_processes'][$code]['features']['automation'] ?? false)) {
            foreach ($state['smart_processes'][$code]['stages'] as $stage) {
                $bp['robots'][$code][$stage['code']] = portal_robots($documentType,
                    $state['smart_processes'][$code]['ids']['stage_prefix'] . $stage['code']);
            }
        }
    }
    foreach ((array) ($bpInput['templates'] ?? []) as $code => $want) {
        if (!isset($types[$want['process']])) {
            $bp['templates'][$code] = null;
            continue;
        }
        [$row, $foundBy, $error] = portal_template_find(portal_document_type($want['process']), (string) $code, (string) $want['name']);
        if ($error !== null) {
            $bp['errors'][] = $error;
        }
        $bp['templates'][$code] = $row ? portal_template_state($row, $want['process'], $foundBy) : null;
        if ($row && $foundBy === 'name') {
            $bp['template_ids'][$code] = (int) $row['ID'];
        }
    }
    foreach ((array) ($bpInput['robots'] ?? []) as $process => $stages) {
        if (!isset($types[$process])) {
            continue;
        }
        foreach ($stages as $stage) {
            $bp['robots'][$process][$stage] = portal_robots(portal_document_type($process),
                $state['smart_processes'][$process]['ids']['stage_prefix'] . $stage);
        }
    }
    $state['bizproc'] = $bp;
}

$state['meta'] = ['main' => defined('SM_VERSION') ? SM_VERSION : '', 'crm' => \Bitrix\Main\ModuleManager::getVersion('crm')];
portal_out($state);
