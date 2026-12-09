<?php
// Выполнение операций плана (src/Diff.php) по порядку; на первой ошибке — стоп.
// Вход: ops. ID разрешаются здесь, по кодам, в момент выполнения: тип, созданный первой операцией,
// уже виден следующим. Операции терпимы к повтору: создать существующее — обновить, удалить
// отсутствующее — пропустить. Шаблон БП и роботы стадии перед заменой выгружаются в backups (CLI пишет
// их в папку резервных копий).

$done = [];
$GLOBALS['PORTAL_BACKUPS'] = [];
foreach ((array) portal_input('ops', []) as $i => $op) {
    try {
        $message = portal_apply_op($op, $portalAdminId);
    } catch (\Throwable $e) {
        $message = $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        portal_out(['done' => $done, 'failed' => ['index' => $i, 'op' => $op['op'] ?? '?', 'message' => $message],
            'backups' => $GLOBALS['PORTAL_BACKUPS']]);
        exit(0);
    }
    if ($message !== true) {
        portal_out(['done' => $done, 'failed' => ['index' => $i, 'op' => $op['op'] ?? '?', 'message' => (string) $message],
            'backups' => $GLOBALS['PORTAL_BACKUPS']]);
        exit(0);
    }
    $done[] = $i;
}
portal_out(['done' => $done, 'failed' => null, 'backups' => $GLOBALS['PORTAL_BACKUPS']]);

/** @return true|string true — выполнено, строка — ошибка */
function portal_apply_op(array $op, int $adminId): true|string
{
    switch ($op['op']) {
        case 'currency.add':
            if (\Bitrix\Currency\CurrencyManager::getCurrencyList()[$op['code']] ?? null) {
                return true;
            }
            $info = \Bitrix\Currency\CurrencyClassifier::getCurrency($op['code'], ['ru', 'en'])
                ?? portal_fail("валюты {$op['code']} нет в классификаторе модуля currency");
            $lang = [];
            foreach (['ru', 'en'] as $lid) {
                $row = $info[strtoupper($lid)] ?? $info['DEFAULT'];
                $lang[$lid] = array_intersect_key($row, array_flip(['FULL_NAME', 'FORMAT_STRING', 'DEC_POINT',
                    'THOUSANDS_VARIANT', 'DECIMALS'])) + ['HIDE_ZERO' => 'Y'];
                $lang[$lid]['FORMAT_STRING'] = PortalModel::currencyFormat($lang[$lid]['FORMAT_STRING']);
            }
            // Курс 1:1 — курсы CLI не ведёт (решение 0004: суммы без пересчёта)
            $ok = \CCurrency::Add(['CURRENCY' => $op['code'], 'NUMCODE' => $info['NUM_CODE'] ?? '', 'AMOUNT' => 1,
                'AMOUNT_CNT' => 1, 'SORT' => 100, 'LANG' => $lang]);
            return $ok ? true : 'валюта ' . $op['code'] . ': ' . portal_errors(null);

        case 'currency.base':
            \CCrmCurrency::SetBaseCurrencyID($op['code']);
            \CCrmCurrency::SetAccountCurrencyID($op['code']);
            return \Bitrix\Currency\CurrencyManager::getBaseCurrency() === $op['code']
                ? true : "базовая валюта не сменилась на {$op['code']}";

        case 'currency.format':
            foreach ($op['formats'] as $lid => $format) {
                if (!\CCurrencyLang::Update($op['code'], $lid, ['FORMAT_STRING' => $format])) {
                    return "валюта {$op['code']} ({$lid}): формат суммы: " . portal_errors(null);
                }
            }
            return true;

        case 'group.create':
        case 'group.update':
            $group = portal_groups()[$op['code']] ?? null;
            $fields = ['NAME' => $op['name'], 'DESCRIPTION' => $op['description']];
            $cgroup = new \CGroup();
            if ($group === null) {
                $id = $cgroup->Add($fields + ['ACTIVE' => 'Y', 'C_SORT' => 100, 'STRING_ID' => $op['code']]);
                return $id ? true : "группа {$op['code']}: " . $cgroup->LAST_ERROR;
            }
            return $cgroup->Update($group['id'], $fields) ? true : "группа {$op['code']}: " . $cgroup->LAST_ERROR;

        case 'type.create':
        case 'type.update':
            $class = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypeDataClass();
            $type = $class::getList(['filter' => ['=CODE' => $op['code']]])->fetchObject();
            if (!$type) {
                $type = $class::createObject();
                $type->set('NAME', $op['code']);
                $type->set('CODE', $op['code']);
            }
            $type->set('TITLE', $op['title']);
            foreach ($op['features'] as $key => $on) {
                $type->set(PortalModel::FEATURES[$key], (bool) $on);
            }
            $result = $type->save();
            if (!$result->isSuccess()) {
                return "смарт-процесс {$op['code']}: " . portal_errors($result);
            }
            portal_category(portal_factory($op['code']));
            return true;

        case 'stage.create':
        case 'stage.update':
            return portal_stage_save($op);

        case 'stage.delete':
            $factory = portal_factory($op['process']);
            $category = portal_category($factory);
            $statusId = portal_stage_prefix($factory, $category->getId()) . $op['code'];
            $row = portal_stage_row($factory, $category->getId(), $statusId);
            if (!$row) {
                return true;
            }
            if (in_array($op['code'], PortalModel::SYSTEM_STAGES, true) || $row['SYSTEM'] === 'Y') {
                return "{$op['process']}: системную стадию {$op['code']} удалить нельзя";
            }
            if (($count = $factory->getItemsCount(['=STAGE_ID' => $statusId])) > 0) {
                return "{$op['process']}: в стадии {$op['code']} элементов: {$count}";
            }
            $result = \Bitrix\Crm\StatusTable::delete($row['ID']);
            return $result->isSuccess() ? true : "{$op['process']}: стадия {$op['code']}: " . portal_errors($result);

        case 'stages.order':
            $factory = portal_factory($op['process']);
            $category = portal_category($factory);
            $prefix = portal_stage_prefix($factory, $category->getId());
            foreach (array_values($op['order']) as $n => $code) {
                $row = portal_stage_row($factory, $category->getId(), $prefix . $code)
                    ?? portal_fail("{$op['process']}: нет стадии {$code} для сортировки");
                $result = \Bitrix\Crm\StatusTable::update($row['ID'], ['SORT' => ($n + 1) * 10]);
                if (!$result->isSuccess()) {
                    return "{$op['process']}: порядок стадии {$code}: " . portal_errors($result);
                }
            }
            return true;

        case 'field.create':
        case 'field.update':
            return portal_field_save($op);

        case 'field.delete':
            $factory = portal_factory($op['process']);
            $name = PortalModel::ufName((int) portal_type($op['process'])->getId(), $op['code']);
            $uf = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $factory->getUserFieldEntityId(), 'FIELD_NAME' => $name])->Fetch();
            if (!$uf) {
                return true;
            }
            // Поле с данными не удаляем: потеря данных необратима — пусть решает человек в интерфейсе
            // Пусто: null, '', [], false; у ссылок (список, сотрудник, файл, crm) и да/нет ещё и 0 — так ядро
            // отдаёт очищенное значение; у чисел 0 — это данные
            $zeroIsEmpty = !in_array($uf['USER_TYPE_ID'], ['integer', 'double'], true);
            $filled = 0;
            foreach ($factory->getItems(['select' => ['ID', $name]]) as $item) {
                $value = $item->get($name);
                $empty = $value === null || $value === '' || $value === [] || $value === false
                    || ($zeroIsEmpty && ($value === 0 || $value === '0'));
                $filled += $empty ? 0 : 1;
            }
            if ($filled > 0) {
                return "{$op['process']}.{$op['code']}: в поле есть данные у элементов: {$filled} — не удаляю";
            }
            return (new \CUserTypeEntity())->Delete($uf['ID']) ? true : "{$op['process']}.{$op['code']}: " . portal_errors(null);

        case 'card.set':
            return portal_card_set($op, $adminId);

        case 'required.set':
            // Атрибут REQUIRED «на всех стадиях» (как галочка «обязательное» в карточке); имя — поле карточки
            $factory = portal_factory($op['process']);
            $scope = \Bitrix\Crm\Attribute\FieldAttributeManager::getEntityScopeByCategory(portal_category($factory)->getId());
            $required = \Bitrix\Crm\Attribute\FieldAttributeType::REQUIRED;
            foreach (array_map('portal_parent_field', $op['remove']) as $name) {
                \Bitrix\Crm\Attribute\FieldAttributeManager::removeEntityConfiguration($required, $name,
                    $factory->getEntityTypeId(), $scope);
            }
            foreach (array_map('portal_parent_field', $op['add']) as $name) {
                \Bitrix\Crm\Attribute\FieldAttributeManager::saveEntityConfiguration(['typeId' => $required,
                    'groups' => [['phaseGroupTypeId' => \Bitrix\Crm\Attribute\FieldAttributePhaseGroupType::ALL]]],
                    $name, $factory->getEntityTypeId(), $scope);
            }
            \Bitrix\Crm\Attribute\FieldAttributeManager::invalidateRuntimeCache($factory->getEntityTypeId(), $scope);
            return true;

        case 'field.required_from':
            // обязательно со стадии до успеха (PIPELINE): ядро сравнивает сортировку стадий, «Провал» за «Успехом» не входит
            $factory = portal_factory($op['process']);
            $category = portal_category($factory);
            $scope = \Bitrix\Crm\Attribute\FieldAttributeManager::getEntityScopeByCategory($category->getId());
            $name = PortalModel::ufName((int) portal_type($op['process'])->getId(), $op['code']);
            $required = \Bitrix\Crm\Attribute\FieldAttributeType::REQUIRED;
            if ($op['stage'] === null) {
                \Bitrix\Crm\Attribute\FieldAttributeManager::removeEntityConfiguration($required, $name, $factory->getEntityTypeId(), $scope);
            } else {
                $prefix = portal_stage_prefix($factory, $category->getId());
                $success = '';
                foreach ($factory->getStages($category->getId()) as $stage) {
                    if ($stage->getSemantics() === \Bitrix\Crm\PhaseSemantics::SUCCESS) {
                        $success = (string) $stage->getStatusId();
                    }
                }
                if ($success === '') {
                    return "{$op['process']}.{$op['code']}: у воронки нет стадии успеха";
                }
                \Bitrix\Crm\Attribute\FieldAttributeManager::saveEntityConfiguration(['typeId' => $required, 'groups' => [[
                    'phaseGroupTypeId' => \Bitrix\Crm\Attribute\FieldAttributePhaseGroupType::PIPELINE,
                    'items' => [['startPhaseId' => $prefix . $op['stage'], 'finishPhaseId' => $success]]]]],
                    $name, $factory->getEntityTypeId(), $scope);
            }
            \Bitrix\Crm\Attribute\FieldAttributeManager::invalidateRuntimeCache($factory->getEntityTypeId(), $scope);
            return true;

        case 'field.visibility':
            // видят только группы (и администраторы); пустой список — снять настройку, видят все
            $factory = portal_factory($op['process']);
            $groups = portal_groups();
            $codes = [];
            foreach ($op['groups'] as $member) {
                $group = $groups[substr($member, strlen('group:'))] ?? null;
                if ($group === null) {
                    return "{$op['process']}.{$op['code']}: группы {$member} нет на портале";
                }
                $codes[] = ['ID' => 'G' . $group['id']];
            }
            \Bitrix\Crm\UserField\Visibility\VisibilityManager::saveEntityConfiguration($codes ?: false,
                PortalModel::ufName((int) portal_type($op['process'])->getId(), $op['code']), $factory->getEntityTypeId(),
                \Bitrix\Main\UserField\Access\Permission\PermissionDictionary::USER_FIELD_VIEW);
            return true;

        case 'requisites.set':
            return portal_requisites_set($op);

        case 'requisites.fields':
            return portal_requisite_fields_set($op);

        case 'kanban.set':
            return portal_kanban_set($op);
        case 'client_layout.set':
            return portal_client_layout_set($op, $adminId);

        case 'relation.bind':
        case 'relation.update':
            return portal_relation_set($op);

        case 'section.create':
        case 'section.update':
            return portal_section_set($op);

        case 'section.order':
            return portal_section_order($op);

        case 'type.section':
            // Перенос типа: ядро сбрасывает его права в ролях — роли идут следующими операциями плана
            $type = portal_type($op['process']);
            $manager = \Bitrix\Crm\Service\Container::getInstance()->getAutomatedSolutionManager();
            $current = (int) $type->getCustomSectionId();
            if ($op['section'] === null) {
                $result = $current > 0 ? $manager->unbindTypeFromAutomatedSolution($type, $current) : null;
            } else {
                $row = portal_section_row($op['section']) ?? portal_fail("нет цифрового рабочего места {$op['section']}");
                $result = $manager->bindTypeToAutomatedSolution($type, (int) $row['ID']);
            }
            return $result === null || $result->isSuccess() ? true
                : "{$op['process']}: рабочее место: " . portal_errors($result);

        case 'role.set':
            return portal_role_set($op);

        case 'option.set':
            \Bitrix\Main\Config\Option::set($op['module'], $op['name'], (string) $op['value']);
            return true;

        case 'template.set':
            return portal_template_set($op);

        case 'robots.set':
            return portal_robots_set($op, $adminId);
    }
    return 'неизвестная операция ' . $op['op'];
}

function portal_stage_row(\Bitrix\Crm\Service\Factory $factory, int $categoryId, string $statusId): ?array
{
    return \Bitrix\Crm\StatusTable::getList(['filter' => ['=ENTITY_ID' => $factory->getStagesEntityId($categoryId),
        '=STATUS_ID' => $statusId]])->fetch() ?: null;
}

function portal_stage_save(array $op): true|string
{
    $factory = portal_factory($op['process']);
    $category = portal_category($factory);
    $statusId = portal_stage_prefix($factory, $category->getId()) . $op['code'];
    $semantics = match ($op['semantics']) {
        'success' => \Bitrix\Crm\PhaseSemantics::SUCCESS,
        'fail' => \Bitrix\Crm\PhaseSemantics::FAILURE,
        default => null,
    };
    $color = $op['color'] ?? match ($op['semantics']) {
        'success' => \Bitrix\Crm\StatusTable::DEFAULT_SUCCESS_COLOR,
        'fail' => \Bitrix\Crm\StatusTable::DEFAULT_FAILURE_COLOR,
        default => \Bitrix\Crm\StatusTable::DEFAULT_PROCESS_COLOR,
    };
    $row = portal_stage_row($factory, $category->getId(), $statusId);
    if ($row) {
        $fields = ['NAME' => $op['name'], 'SEMANTICS' => $semantics];
        if (isset($op['color'])) {
            $fields['COLOR'] = $op['color'];
        }
        $result = \Bitrix\Crm\StatusTable::update($row['ID'], $fields);
    } else {
        // Точный порядок задаёт следующая операция stages.order. Но семантику ядро выводит из SORT при add
        // (StatusTable::onBeforeAdd): стадия без SEMANTICS после успешной становится провальной, и stages.order
        // это уже не исправит. Поэтому рабочая — сразу перед успешной, провальная — после неё.
        $entityId = $factory->getStagesEntityId($category->getId());
        $success = \Bitrix\Crm\StatusTable::getList(['select' => ['SORT'], 'limit' => 1,
            'filter' => ['=ENTITY_ID' => $entityId, '=SEMANTICS' => \Bitrix\Crm\PhaseSemantics::SUCCESS]])->fetch();
        $successSort = $success ? (int) $success['SORT'] : 0;
        $sort = $semantics === null ? max(1, $successSort - 1) : $successSort + 1000;
        $result = \Bitrix\Crm\StatusTable::add(['ENTITY_ID' => $entityId,
            'STATUS_ID' => $statusId, 'NAME' => $op['name'], 'NAME_INIT' => $op['name'], 'SORT' => $sort,
            'SYSTEM' => 'N', 'COLOR' => $color, 'SEMANTICS' => $semantics, 'CATEGORY_ID' => $category->getId()]);
    }
    return $result->isSuccess() ? true : "{$op['process']}: стадия {$op['code']}: " . portal_errors($result);
}

function portal_field_save(array $op): true|string
{
    $type = portal_type($op['process']);
    $factory = portal_factory($op['process']);
    $entityId = $factory->getUserFieldEntityId();
    $name = PortalModel::ufName((int) $type->getId(), $op['code']);
    $existing = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $entityId, 'FIELD_NAME' => $name])->Fetch() ?: null;
    $settings = $existing && is_array($existing['SETTINGS']) ? $existing['SETTINGS'] : [];
    foreach ($op['settings'] ?? [] as $key => $value) {
        $settings[$key] = $value;
    }
    if ($op['field_type'] === 'crm') {
        foreach ($settings as $key => $value) {
            if ($value === 'Y' && (preg_match('/^DYNAMIC_\d+$/', (string) $key) || in_array($key, ['LEAD', 'DEAL', 'CONTACT', 'COMPANY'], true))) {
                $settings[$key] = 'N';
            }
        }
        foreach ($op['link'] as $target) {
            $key = in_array($target, ['LEAD', 'DEAL', 'CONTACT', 'COMPANY'], true)
                ? $target : 'DYNAMIC_' . portal_type($target)->getEntityTypeId();
            $settings[$key] = 'Y';
        }
    }
    $labels = ['ru' => $op['label'], 'en' => $op['label']];
    $fields = ['MANDATORY' => $op['required'] ? 'Y' : 'N', 'SETTINGS' => $settings, 'EDIT_FORM_LABEL' => $labels,
        'LIST_COLUMN_LABEL' => $labels, 'LIST_FILTER_LABEL' => $labels];
    $entity = new \CUserTypeEntity();
    if ($existing) {
        $id = $entity->Update($existing['ID'], $fields) ? (int) $existing['ID'] : 0;
    } else {
        $id = (int) $entity->Add($fields + ['ENTITY_ID' => $entityId, 'FIELD_NAME' => $name, 'USER_TYPE_ID' => $op['field_type'],
            'XML_ID' => $op['code'], 'MULTIPLE' => $op['multiple'] ? 'Y' : 'N', 'SHOW_IN_LIST' => 'Y', 'EDIT_IN_LIST' => 'Y']);
    }
    if (!$id) {
        return "{$op['process']}.{$op['code']}: " . portal_errors(null);
    }
    return isset($op['items']) ? portal_enum_save($id, $op) : true;
}

/** Значения списка по коду (XML_ID): есть — обновить подпись и порядок, нет — добавить; чужие не трогаем. */
function portal_enum_save(int $fieldId, array $op): true|string
{
    $byCode = [];
    $rs = \CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $fieldId]);
    while ($enum = $rs->Fetch()) {
        $byCode[(string) $enum['XML_ID']] = (int) $enum['ID'];
    }
    $values = [];
    foreach (array_values($op['items']) as $n => $item) {
        $key = $byCode[$item['code']] ?? 'n' . $n;
        $values[$key] = ['VALUE' => $item['value'], 'XML_ID' => $item['code'], 'SORT' => ($n + 1) * 10, 'DEF' => 'N'];
    }
    return (new \CUserFieldEnum())->SetEnumValues($fieldId, $values)
        ? true : "{$op['process']}.{$op['code']}: значения списка: " . portal_errors(null);
}

/**
 * Страна реквизитов: недостающие штатные шаблоны страны — из getFixedPresetList (как installDefaultPresets ядра),
 * страна по умолчанию (crm_requisite_preset_country_id), чужие шаблоны без реквизитов — выключить.
 */
function portal_requisites_set(array $op): true|string
{
    $countryId = (int) GetCountryIdByCode($op['code']);
    if ($countryId <= 0) {
        return "нет страны {$op['code']}";
    }
    $preset = \Bitrix\Crm\EntityPreset::getSingleInstance();
    $requisite = \Bitrix\Crm\EntityRequisite::getSingleInstance();
    $sort = 500;
    foreach (\Bitrix\Crm\EntityRequisite::getFixedPresetList() as $fixed) {
        if ((int) $fixed['COUNTRY_ID'] !== $countryId || !in_array((string) $fixed['XML_ID'], $op['add'], true)) {
            continue;
        }
        $row = $preset->getList(['filter' => ['=ENTITY_TYPE_ID' => \Bitrix\Crm\EntityPreset::Requisite,
            '=XML_ID' => $fixed['XML_ID']], 'select' => ['ID']])->fetch();
        if ($row) {
            \Bitrix\Crm\PresetTable::update((int) $row['ID'], ['ACTIVE' => 'Y']);
            continue;
        }
        $fields = ['ENTITY_TYPE_ID' => \Bitrix\Crm\EntityPreset::Requisite, 'COUNTRY_ID' => $countryId,
            'DATE_CREATE' => new \Bitrix\Main\Type\DateTime(), 'CREATED_BY_ID' => 0, 'NAME' => $fixed['NAME'],
            'ACTIVE' => 'Y', 'SORT' => $sort += 10, 'XML_ID' => $fixed['XML_ID'], 'SETTINGS' => $fixed['SETTINGS']];
        $result = \Bitrix\Crm\PresetTable::add($fields);
        if (!$result->isSuccess()) {
            return "шаблон реквизитов {$fixed['NAME']}: " . implode('; ', $result->getErrorMessages());
        }
        // как installDefaultPresets ядра: поля шаблона — в используемые (метод защищённый)
        $change = new \ReflectionMethod($requisite, 'processPresetSettingsChange');
        $change->setAccessible(true);
        $change->invoke($requisite, $fields);
    }
    \Bitrix\Main\Config\Option::set('crm', 'crm_requisite_preset_country_id', $countryId);
    $rows = $preset->getList(['filter' => ['=ENTITY_TYPE_ID' => \Bitrix\Crm\EntityPreset::Requisite, '!=COUNTRY_ID' => $countryId,
        '=ACTIVE' => 'Y'], 'select' => ['ID', 'NAME']]);
    while ($row = $rows->fetch()) {
        if (in_array((string) $row['NAME'], $op['deactivate'], true)
            && \Bitrix\Crm\RequisiteTable::getCount(['=PRESET_ID' => (int) $row['ID']]) === 0) {
            \Bitrix\Crm\PresetTable::update((int) $row['ID'], ['ACTIVE' => 'N']);
        }
    }
    $preset->clearCache();
    return true;
}

/**
 * Поля шаблона реквизитов по спецификации: оставшиеся сохраняют ID и подпись, новые получают следующий ID; порядок —
 * SORT 510, 520…; все — в короткий список. Данные убранных полей в реквизитах не трогаются.
 */
function portal_requisite_fields_set(array $op): true|string
{
    $preset = \Bitrix\Crm\EntityPreset::getSingleInstance();
    $row = $preset->getList(['filter' => ['=ENTITY_TYPE_ID' => \Bitrix\Crm\EntityPreset::Requisite, '=XML_ID' => $op['xml_id']],
        'select' => ['ID', 'SETTINGS']])->fetch();
    if (!$row) {
        return "шаблон реквизитов {$op['xml_id']}: нет на портале";
    }
    $settings = is_string($row['SETTINGS']) ? unserialize($row['SETTINGS'], ['allowed_classes' => false]) : $row['SETTINGS'];
    $settings = is_array($settings) ? $settings : [];
    $byName = [];
    $lastId = (int) ($settings['LAST_FIELD_ID'] ?? 0);
    foreach ((array) ($settings['FIELDS'] ?? []) as $field) {
        $byName[(string) ($field['FIELD_NAME'] ?? '')] = $field;
        $lastId = max($lastId, (int) ($field['ID'] ?? 0));
    }
    $fields = [];
    foreach ($op['fields'] as $i => $name) {
        $field = $byName[$name] ?? ['ID' => ++$lastId, 'FIELD_NAME' => $name, 'FIELD_TITLE' => ''];
        $field['IN_SHORT_LIST'] = 'Y';
        $field['SORT'] = 510 + $i * 10;
        $fields[] = $field;
    }
    $settings['FIELDS'] = $fields;
    $settings['LAST_FIELD_ID'] = $lastId;
    $result = $preset->update((int) $row['ID'], ['SETTINGS' => $settings]);
    if (!$result->isSuccess()) {
        return "шаблон реквизитов «{$op['name']}»: " . implode('; ', $result->getErrorMessages());
    }
    $preset->clearCache();
    return true;
}

/** «Клиент» в карточке: client_layout в общей настройке редактора (прочие её опции сохраняются). */
function portal_client_layout_set(array $op, int $adminId): true|string
{
    global $CACHE_MANAGER;
    $factory = portal_factory($op['process']);
    $config = new \Bitrix\Crm\Entity\EntityEditorConfig($factory->getEntityTypeId(), $adminId,
        \Bitrix\Crm\Entity\EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => portal_category($factory)->getId()]);
    $name = $config->getConfigId() . '_common_opts';
    $opts = \CUserOptions::GetOption('crm.entity.editor', $name, [], 0);
    $opts = is_array($opts) ? $opts : [];
    $opts['client_layout'] = (string) PortalModel::CLIENT_LAYOUT_IDS[$op['layout']];
    $CACHE_MANAGER->cleanDir('user_option');
    return \CUserOptions::SetOption('crm.entity.editor', $name, $opts, true, 0)
        ? true : "{$op['process']}: режим поля «Клиент» не записан";
}

/**
 * Поля карточки канбана — общая настройка (пользователь 0, имя с _common), как «для всех» в интерфейсе; личные
 * настройки сотрудников этого канбана удаляются (иначе перекрыли бы общую). Подпись поля — прежняя, иначе из окна
 * настройки канбана, подпись своего поля, название родителя или штатная подпись типа.
 */
function portal_kanban_set(array $op): true|string
{
    global $DB, $CACHE_MANAGER;
    $type = portal_type($op['process']);
    $factory = portal_factory($op['process']);
    $option = portal_kanban_option($factory);
    $was = \CUserOptions::GetOption('crm', $option . '_common', [], 0);
    $was = is_array($was) ? $was : [];
    $labels = [];
    $rs = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $factory->getUserFieldEntityId(), 'LANG' => 'ru']);
    while ($uf = $rs->Fetch()) {
        $labels[(string) $uf['FIELD_NAME']] = (string) $uf['EDIT_FORM_LABEL'];
    }
    // подписи — как в окне настройки канбана (getPopupFields): «Сумма и валюта», «Последняя активность»…
    $popup = [];
    $entity = \Bitrix\Crm\Kanban\Entity::getInstance(\CCrmOwnerType::ResolveName($factory->getEntityTypeId()));
    foreach ($entity ? $entity->getPopupFields('view') : [] as $popupField) {
        $popup[(string) $popupField['NAME']] = (string) $popupField['LABEL'];
    }
    $fields = [];
    foreach ($op['fields'] as $field) {
        $name = portal_parent_field(isset($labels['UF_CRM_' . $type->getId() . '_' . $field])
            ? 'UF_CRM_' . $type->getId() . '_' . $field : $field);
        $parent = preg_match('/^PARENT_ID_(\d+)$/', $name, $m)
            ? \Bitrix\Crm\Service\Container::getInstance()->getTypeByEntityTypeId((int) $m[1])?->getTitle() : null;
        $fields[$name] = (string) ($was[$name] ?? $popup[$name] ?? $labels[$name] ?? $parent ?? $factory->getFieldCaption($name));
    }
    $DB->Query("DELETE FROM b_user_option WHERE CATEGORY = 'crm' AND USER_ID > 0 AND NAME IN ('" . $DB->ForSql($option)
        . "', '" . $DB->ForSql($option . '_common') . "')");
    $CACHE_MANAGER->cleanDir('user_option');
    return \CUserOptions::SetOption('crm', $option . '_common', $fields, true)
        ? true : "{$op['process']}: карточка канбана не записана";
}

/** Связь типа с родителем: «Связи → Привязка к элементам CRM» в настройках типа. */
function portal_relation_set(array $op): true|string
{
    $identifier = new \Bitrix\Crm\RelationIdentifier((int) portal_type($op['code'])->getEntityTypeId(),
        (int) portal_type($op['process'])->getEntityTypeId());
    $settings = (new \Bitrix\Crm\Relation\Settings())->setRelationType(\Bitrix\Crm\Relation\RelationType::BINDING)
        ->setIsChildrenListEnabled((bool) $op['children_tab']);
    $manager = \Bitrix\Crm\Service\Container::getInstance()->getRelationManager();
    $relation = new \Bitrix\Crm\Relation($identifier, $settings);
    $result = $op['op'] === 'relation.bind' ? $manager->bindTypes($relation) : $manager->updateTypesBinding($relation);
    return $result->isSuccess() ? true
        : "{$op['process']} → {$op['code']}: " . implode('; ', $result->getErrorMessages());
}

function portal_card_set(array $op, int $adminId): true|string
{
    $type = portal_type($op['process']);
    $factory = portal_factory($op['process']);
    $category = portal_category($factory);
    $ufPrefix = 'UF_CRM_' . $type->getId() . '_';
    $own = [];
    $rs = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $factory->getUserFieldEntityId()]);
    while ($uf = $rs->Fetch()) {
        $own[substr((string) $uf['FIELD_NAME'], strlen($ufPrefix))] = (string) $uf['FIELD_NAME'];
    }
    $config = new \Bitrix\Crm\Entity\EntityEditorConfig($factory->getEntityTypeId(), $adminId,
        \Bitrix\Crm\Entity\EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => $category->getId()]);
    // options элемента (кнопка оплаты у суммы и т. п.) — настройка из интерфейса, спецификацией не ведётся: сохраняем
    $options = [];
    foreach ((array) $config->get() as $section) {
        foreach ((array) ($section['elements'] ?? []) as $element) {
            if (isset($element['name'], $element['options']) && is_array($element['options'])) {
                $options[(string) $element['name']] = $element['options'];
            }
        }
    }
    $sections = [];
    foreach ($op['blocks'] as $block) {
        $elements = [];
        foreach ($block['fields'] as $field) {
            $name = $own[$field] ?? portal_parent_field($field);
            // optionFlags "1" — «показывать всегда»; "0" — пустое поле скрыто в режиме просмотра
            $element = ['name' => $name, 'optionFlags' => in_array($field, $block['hidden_when_empty'], true) ? '0' : '1'];
            if (isset($options[$name])) {
                $element['options'] = $options[$name];
            }
            if (isset($block['titles'][$field])) {
                $element['title'] = $block['titles'][$field];
            }
            $elements[] = $element;
        }
        $sections[] = ['name' => $block['block'], 'title' => $block['title'], 'type' => 'section', 'elements' => $elements];
    }
    $errors = [];
    if (!$config->check($sections, $errors)) {
        return "{$op['process']}: карточка: " . implode('; ', $errors);
    }
    // Личные настройки карточки перекрыли бы общую — карточка по спецификации у всех
    $config->forceCommonScopeForAll();
    $config->set($sections);
    return true;
}

/**
 * Создать или переименовать рабочее место. Ядро выводит код раздела из названия (и пересоздаёт его при
 * переименовании) — код возвращается по спецификации: в разделе интранета и в рабочем месте CRM.
 */
function portal_section_set(array $op): true|string
{
    if (!\Bitrix\Main\Loader::includeModule('intranet')) {
        return 'цифровые рабочие места: не подключается модуль intranet';
    }
    $manager = \Bitrix\Crm\Service\Container::getInstance()->getAutomatedSolutionManager();
    $row = portal_section_row($op['find'] ?? $op['code']) ?? portal_section_row($op['code']);
    if ($row === null) {
        $result = $manager->addAutomatedSolution(['TITLE' => $op['title']]);
        if (!$result->isSuccess()) {
            return "рабочее место {$op['code']}: " . portal_errors($result);
        }
        $id = (int) ($result->getData()['fields']['ID'] ?? 0);
        if ($id <= 0) {
            return "рабочее место {$op['code']}: цифровые рабочие места недоступны на этом портале";
        }
    } else {
        $id = (int) $row['ID'];
        if ($row['TITLE'] !== $op['title']) {
            $result = $manager->updateAutomatedSolution($id, ['TITLE' => $op['title']]);
            if (!$result->isSuccess()) {
                return "рабочее место {$op['code']}: " . portal_errors($result);
            }
        }
    }
    $row = \Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable::getById($id)->fetch();
    if ($row['CODE'] !== $op['code']) {
        $result = \Bitrix\Intranet\CustomSection\Entity\CustomSectionTable::update((int) $row['INTRANET_CUSTOM_SECTION_ID'],
            ['CODE' => $op['code']]);
        if ($result->isSuccess()) {
            $result = \Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable::update($id, ['CODE' => $op['code']]);
        }
        if (!$result->isSuccess()) {
            return "рабочее место {$op['code']}: код раздела: " . portal_errors($result);
        }
    }
    \Bitrix\Crm\Integration\IntranetManager::clearLeftMenuCache();
    \Bitrix\Crm\Service\Container::getInstance()->getRouter()->reInit();
    return true;
}

/** Порядок вкладок места: страницам типов спецификации SORT 100, 200…; прочие страницы не трогаются. */
function portal_section_order(array $op): true|string
{
    $row = portal_section_row($op['code']) ?? portal_fail("нет цифрового рабочего места {$op['code']}");
    $sortByEntityType = [];
    foreach ($op['types'] as $i => $code) {
        $sortByEntityType[portal_type($code)->getEntityTypeId()] = ($i + 1) * 100;
    }
    foreach (portal_section_pages((int) $row['INTRANET_CUSTOM_SECTION_ID']) as $page) {
        $sort = $sortByEntityType[$page['entity_type_id']] ?? null;
        if ($sort !== null && $sort !== $page['sort']) {
            $result = \Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable::update($page['id'], ['SORT' => $sort]);
            if (!$result->isSuccess()) {
                return "рабочее место {$op['code']}: порядок вкладок: " . portal_errors($result);
            }
        }
    }
    \Bitrix\Crm\Integration\IntranetManager::clearLeftMenuCache();
    return true;
}

function portal_role_set(array $op): true|string
{
    $types = portal_types();
    $entityByCode = [];
    foreach (portal_permission_entities($types) as $entity => $info) {
        $entityByCode[$info['code']] = ['entity' => $entity, 'prefix' => $info['prefix']];
    }
    $levels = portal_levels();
    $permissions = [];
    foreach ($op['permissions'] as $key => $perms) {
        $entity = $entityByCode[$key]['entity'] ?? $key;
        $prefix = $entityByCode[$key]['prefix'] ?? '';
        foreach ($perms as $perm => $value) {
            $encode = function ($v) use ($perm, $levels, $prefix) {
                if ($perm !== PortalModel::TRANSITION) {
                    return ['ATTR' => $levels[$v ?? 'none'], 'SETTINGS' => null];
                }
                $settings = is_array($v) ? array_map(fn ($s) => $prefix . $s, $v)
                    : [PortalModel::TRANSITION_WORDS[$v ?? 'blocked']];
                return ['ATTR' => '', 'SETTINGS' => $settings];
            };
            // у TRANSITION без умолчания строки «-» нет — иначе state прочтёт её как blocked
            if ($value['default'] !== null || $perm !== PortalModel::TRANSITION) {
                $permissions[$entity][$perm]['-'] = $encode($value['default']);
            }
            foreach ($value['stages'] as $stage => $stageValue) {
                $permissions[$entity][$perm]['STAGE_ID'][$prefix . $stage] = $encode($stageValue);
            }
        }
    }
    // Роль CRM — GROUP_CODE пуст; роль рабочего места — AUTOMATED_SOLUTION_<ID>, код тот же
    $groupCode = null;
    if (isset($op['section'])) {
        $section = portal_section_row($op['section']) ?? portal_fail("нет цифрового рабочего места {$op['section']}");
        $groupCode = PortalModel::SECTION_ROLE_GROUP_PREFIX . $section['ID'];
    }
    $groupFilter = $groupCode === null ? ['LOGIC' => 'OR', ['=GROUP_CODE' => null], ['=GROUP_CODE' => '']]
        : ['=GROUP_CODE' => $groupCode];
    $role = \Bitrix\Crm\Security\Role\Model\RoleTable::getList(['filter' => ['=CODE' => $op['code'], $groupFilter],
        'select' => ['ID']])->fetch();
    $crmRole = new \CCrmRole();
    if ($role) {
        $roleId = (int) $role['ID'];
        // права вне спецификации (не READ…HIDE_SUM, TRANSITION) сохраняем как есть
        $known = array_merge(PortalModel::ATTR_PERMS, [PortalModel::TRANSITION]);
        foreach (\CCrmRole::getRolePermissionsAndSettings($roleId) as $entity => $perms) {
            foreach ($perms as $perm => $value) {
                if (!in_array($perm, $known, true)) {
                    $permissions[$entity][$perm] = $value;
                }
            }
        }
    } else {
        $fields = ['NAME' => $op['name'], 'CODE' => $op['code'], 'IS_SYSTEM' => 'N', 'PERMISSIONS' => []]
            + ($groupCode === null ? [] : ['GROUP_CODE' => $groupCode]);
        $roleId = (int) $crmRole->Add($fields);
        if (!$roleId) {
            return "роль {$op['code']}: " . ($fields['RESULT_MESSAGE'] ?? $crmRole->LAST_ERROR);
        }
    }
    $fields = ['NAME' => $op['name'], 'PERMISSIONS' => $permissions];
    if (!$crmRole->Update($roleId, $fields)) {
        return "роль {$op['code']}: " . ($fields['RESULT_MESSAGE'] ?? $crmRole->LAST_ERROR);
    }
    $groups = portal_groups();
    $relations = [];
    foreach ($op['members'] as $member) {
        $code = substr($member, strlen('group:'));
        $relations[] = 'G' . ($groups[$code]['id'] ?? portal_fail("роль {$op['code']}: нет группы {$code}"));
    }
    \Bitrix\Crm\Security\Role\Model\RoleRelationTable::updateForRole($roleId, $relations);
    \CCrmRole::ClearCache();
    return true;
}

/** Шаблон БП: найти по коду (или имени), выгрузить текущий в резервную копию, импортировать по тому же ID. */
function portal_template_set(array $op): true|string
{
    $documentType = portal_document_type($op['process']);
    [$row, , $error] = portal_template_find($documentType, $op['code'], $op['name']);
    if ($error !== null) {
        return $error;
    }
    $id = $row ? (int) $row['ID'] : 0;
    if ($id > 0) {
        $GLOBALS['PORTAL_BACKUPS'][] = ['name' => "template-{$op['code']}-{$id}.bpt",
            'content' => base64_encode((string) \CBPWorkflowTemplateLoader::exportTemplate($id))];
    }
    $datum = base64_decode((string) $op['bpt']);
    // Проверка свойств действий — та же, что при импорте в дизайнере (ImportTemplateChecker)
    $newId = \CBPWorkflowTemplateLoader::ImportTemplate($id, $documentType, (int) $op['auto_execute'], $op['name'],
        (string) $op['description'], $datum, $op['code']);
    if (!$newId) {
        return "шаблон {$op['code']}: импорт не выполнен — " . portal_errors(null);
    }
    $active = $op['active'] ? 'Y' : 'N';
    $current = \CBPWorkflowTemplateLoader::GetList([], ['ID' => $newId], false, false, ['ID', 'ACTIVE'])->Fetch();
    if ($current && $current['ACTIVE'] !== $active) {
        \CBPWorkflowTemplateLoader::Update($newId, ['ACTIVE' => $active]);
    }
    return true;
}

/** Роботы стадии — целиком по спецификации; текущие — в резервную копию. Шаблон в TemplateId — по коду. */
function portal_robots_set(array $op, int $adminId): true|string
{
    $documentType = portal_document_type($op['process']);
    $factory = portal_factory($op['process']);
    $statusId = portal_stage_prefix($factory, portal_category($factory)->getId()) . $op['stage'];
    $errors = [];
    $robots = portal_template_markers($op['robots'], $errors);
    if ($errors) {
        return implode('; ', $errors);
    }
    $current = portal_robots($documentType, $statusId);
    if ($current) {
        $GLOBALS['PORTAL_BACKUPS'][] = ['name' => "robots-{$op['process']}-{$op['stage']}.json",
            'content' => base64_encode(json_encode($current, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))];
    }
    $template = new \Bitrix\Bizproc\Automation\Engine\Template($documentType, $statusId);
    $result = $template->save($robots, $adminId);
    return $result->isSuccess() ? true : "роботы {$op['process']}/{$op['stage']}: " . portal_errors($result);
}

/** @@PORTAL-TEMPLATE:КОД@@ (шаблон создан этим же apply) → ID шаблона по SYSTEM_CODE. */
function portal_template_markers(mixed $value, array &$errors): mixed
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = portal_template_markers($item, $errors);
        }
        return $value;
    }
    if (!is_string($value) || !str_contains($value, '@@PORTAL-TEMPLATE:')) {
        return $value;
    }
    return preg_replace_callback('/@@PORTAL-TEMPLATE:([A-Z][A-Z0-9_]*)@@/', function (array $m) use (&$errors) {
        $row = \CBPWorkflowTemplateLoader::GetList([], ['SYSTEM_CODE' => $m[1]], false, false, ['ID'])->Fetch();
        if (!$row) {
            $errors[] = "нет шаблона БП с кодом {$m[1]}";
            return $m[0];
        }
        return (string) $row['ID'];
    }, $value);
}