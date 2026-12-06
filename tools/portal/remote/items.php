<?php
// Элементы смарт-процесса по кодам полей (команда items): чтение или запись.
// Вход: process, fields (коды: TITLE и свои поля), mode = read | write, ops (для write: create/update).
// Значения: строка; boolean — true/false; enumeration — код значения (XML_ID), у множественного — список кодов;
// date — ГГГГ-ММ-ДД; money — «1234.50|KZT»; crm (привязка к одному типу, links: код поля → код связанного
// смарт-процесса) — название элемента, ID ищется по нему. skip_required — не проверять обязательные свои поля
// (разовая загрузка, где их ещё нечем заполнить; правка в карточке потом потребует заполнить).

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
    $info = ['name' => $name, 'type' => (string) $uf['USER_TYPE_ID'], 'multiple' => $uf['MULTIPLE'] === 'Y',
        'byCode' => [], 'byId' => []];
    if ($info['type'] === 'enumeration') {
        $rs = \CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $uf['ID']]);
        while ($enum = $rs->Fetch()) {
            $info['byCode'][(string) $enum['XML_ID']] = (int) $enum['ID'];
            $info['byId'][(int) $enum['ID']] = (string) $enum['XML_ID'];
        }
    }
    if ($info['type'] === 'crm') {
        $linked = (string) (portal_input('links', [])[$code] ?? portal_fail("{$process}.{$code}: не указан связанный тип"));
        $info['link'] = $linked;
        $info['titleById'] = [];
        $info['idsByTitle'] = [];
        foreach (portal_factory($linked)->getItems(['select' => ['ID', 'TITLE'], 'order' => ['ID' => 'ASC']]) as $linkedItem) {
            $title = (string) $linkedItem->getTitle();
            $info['titleById'][$linkedItem->getId()] = $title;
            $info['idsByTitle'][mb_strtolower($title, 'UTF-8')][] = $linkedItem->getId();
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
            'enumeration' => $info['multiple']
                ? array_values(array_filter(array_map(fn ($id) => $info['byId'][(int) $id] ?? null, (array) $value)))
                : ($info['byId'][(int) $value] ?? null),
            'date' => $value instanceof \Bitrix\Main\Type\Date ? $value->format('Y-m-d') : '',
            // «100|KZT» → «100.00|KZT», как в Items::money
            'money' => (string) $value === '' ? ''
                : (function (string $v): string {
                    [$sum, $currency] = array_pad(explode('|', $v, 2), 2, '');
                    return number_format(round((float) $sum, 2), 2, '.', '') . '|' . $currency;
                })((string) $value),
            // одно значение: «5» или «T412_5» — ID в конце
            'crm' => preg_match('/(\d+)$/', (string) $value, $m) ? ($info['titleById'][(int) $m[1]] ?? "#{$m[1]}") : '',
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
            'enumeration' => $info['multiple']
                ? array_map(fn ($c) => $info['byCode'][$c] ?? portal_fail("{$process}.{$code}: нет значения списка {$c}"), $value)
                : ($info['byCode'][$value] ?? portal_fail("{$process}.{$code}: нет значения списка {$value}")),
            'date' => $value === '' ? null : new \Bitrix\Main\Type\Date($value, 'Y-m-d'),
            'money' => $value === '' ? null : $value,
            'crm' => $value === '' ? null : (count($ids = $info['idsByTitle'][mb_strtolower($value, 'UTF-8')] ?? []) === 1
                ? $ids[0] : portal_fail("{$process}.{$code}: «{$value}» в {$info['link']} — элементов " . count($ids))),
            default => $value,
        });
    }
};

if (portal_input('mode', 'read') === 'read') {
    $rows = [];
    foreach ($factory->getItems(['select' => array_merge(['ID'], array_column($meta, 'name')), 'order' => ['ID' => 'ASC']]) as $item) {
        $rows[] = $read($item);
    }
    $links = [];
    foreach ($meta as $code => $info) {
        if ($info['type'] === 'crm') {
            $titles = [];
            foreach ($info['titleById'] as $title) {
                $titles[mb_strtolower($title, 'UTF-8')][] = $title;
            }
            $links[$code] = ['process' => $info['link'], 'titles' => $titles];
        }
    }
    portal_out(['items' => $rows, 'links' => $links]);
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
    if (portal_input('skip_required', false)) {
        $operation->disableCheckRequiredUserFields();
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
