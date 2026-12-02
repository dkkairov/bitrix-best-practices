<?php
// Элементы смарт-процесса по кодам полей (команда items): чтение или запись.
// Вход: process, fields (коды: TITLE и свои поля), mode = read | write, ops (для write: create/update).
// Значения: строка; boolean — true/false; enumeration — код значения (XML_ID).

$process = (string) portal_input('process', '');
$factory = portal_factory($process);
$typeId = (int) portal_type($process)->getId();

// код поля → [имя на портале, тип, ID значений списка по коду и обратно]
$meta = [];
foreach ((array) portal_input('fields', []) as $code) {
    if ($code === 'TITLE') {
        $meta[$code] = ['name' => 'TITLE', 'type' => 'string'];
        continue;
    }
    $name = PortalModel::ufName($typeId, $code);
    $uf = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $factory->getUserFieldEntityId(), 'FIELD_NAME' => $name])->Fetch()
        ?: portal_fail("{$process}: нет поля {$code} — сначала apply спецификации");
    $info = ['name' => $name, 'type' => (string) $uf['USER_TYPE_ID'], 'byCode' => [], 'byId' => []];
    if ($info['type'] === 'enumeration') {
        $rs = \CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $uf['ID']]);
        while ($enum = $rs->Fetch()) {
            $info['byCode'][(string) $enum['XML_ID']] = (int) $enum['ID'];
            $info['byId'][(int) $enum['ID']] = (string) $enum['XML_ID'];
        }
    }
    $meta[$code] = $info;
}

$read = function (\Bitrix\Crm\Item $item) use ($meta): array {
    $row = ['id' => $item->getId()];
    foreach ($meta as $code => $info) {
        $value = $item->get($info['name']);
        $row[$code] = match ($info['type']) {
            'boolean' => (bool) $value,
            'enumeration' => $info['byId'][(int) $value] ?? null,
            default => $value === null ? '' : (string) $value,
        };
    }
    return $row;
};

$write = function (\Bitrix\Crm\Item $item, array $values) use ($meta, $process): void {
    foreach ($values as $code => $value) {
        $info = $meta[$code] ?? portal_fail("{$process}: поле {$code} не запрошено");
        $item->set($info['name'], match ($info['type']) {
            'boolean' => $value ? 1 : 0,
            'enumeration' => $info['byCode'][$value] ?? portal_fail("{$process}.{$code}: нет значения списка {$value}"),
            default => $value,
        });
    }
};

if (portal_input('mode', 'read') === 'read') {
    $rows = [];
    foreach ($factory->getItems(['select' => array_merge(['ID'], array_column($meta, 'name')), 'order' => ['ID' => 'ASC']]) as $item) {
        $rows[] = $read($item);
    }
    portal_out(['items' => $rows]);
    return;
}

$context = new \Bitrix\Crm\Service\Context();
$context->setUserId($portalAdminId);
$done = 0;
foreach ((array) portal_input('ops', []) as $i => $op) {
    if ($op['op'] === 'create') {
        $item = $factory->createItem();
        $write($item, $op['values']);
        $operation = $factory->getAddOperation($item, $context);
    } else {
        $item = $factory->getItem((int) $op['id']) ?? portal_fail("{$process}: нет элемента {$op['id']}");
        $write($item, $op['values']);
        $operation = $factory->getUpdateOperation($item, $context);
    }
    $result = $operation->launch();
    if (!$result->isSuccess()) {
        portal_flush_search_index();
        portal_out(['done' => $done, 'failed' => ['index' => $i, 'message' => portal_errors($result)]]);
        return;
    }
    $done++;
}
portal_flush_search_index();
portal_out(['done' => $done]);
