<?php

declare(strict_types=1);

function articlesCsv(string $body): array
{
    $file = tempnam(sys_get_temp_dir(), 'items');
    file_put_contents($file, "\xEF\xBB\xBFKIND,CATEGORY,TITLE,ACTIVE\n" . $body);
    try {
        return Items::readCsv($file);
    } finally {
        unlink($file);
    }
}

test('Импорт: CSV с BOM, список по коду или подписи, да/нет — к канону', function () {
    $rows = articlesCsv("EXPENSE,ОФИС,Аренда,Y\nДоход,ПРОДАЖИ,\"Выручка, услуги\",N\n");
    $items = Items::normalize($rows, sampleSpec()['smart_processes']['TEST_ARTICLES'], ['KIND', 'CATEGORY', 'TITLE'], 'TEST_ARTICLES');
    assertSame(['KIND' => 'EXPENSE', 'CATEGORY' => 'ОФИС', 'TITLE' => 'Аренда', 'ACTIVE' => true], $items[0]);
    assertSame(['KIND' => 'INCOME', 'CATEGORY' => 'ПРОДАЖИ', 'TITLE' => 'Выручка, услуги', 'ACTIVE' => false], $items[1]);
});

test('Импорт: дубль ключа в файле, чужой столбец, значение не из списка — ошибки', function () {
    $type = sampleSpec()['smart_processes']['TEST_ARTICLES'];
    $key = ['KIND', 'CATEGORY', 'TITLE'];
    assertThrows(fn () => Items::normalize(articlesCsv("EXPENSE,ОФИС,Аренда,Y\nEXPENSE,офис,аренда ,Y\n"), $type, $key, 'T'),
        'ключ повторяет строку 2');
    assertThrows(fn () => Items::normalize(articlesCsv("PROFIT,ОФИС,Аренда,Y\n"), $type, $key, 'T'), 'нет в списке');
    assertThrows(fn () => Items::normalize([['TITLE' => 'x', 'NOPE' => '1']], $type, ['TITLE'], 'T'), 'столбец NOPE');
});

test('Импорт: повторный запуск ничего не создаёт; отличия — только с --update', function () {
    $type = sampleSpec()['smart_processes']['TEST_ARTICLES'];
    $key = ['KIND', 'CATEGORY', 'TITLE'];
    $want = Items::normalize(articlesCsv("EXPENSE,ОФИС,Аренда,Y\nEXPENSE,ОФИС,Связь,Y\n"), $type, $key, 'T');
    $first = Items::plan($want, [], $key, false);
    assertSame(['create', 'create'], array_column($first['ops'], 'op'));
    $live = [['id' => 7] + $want[0], ['id' => 8] + $want[1]];
    assertSame([], Items::plan($want, $live, $key, false)['ops'], 'второй запуск — изменений нет');
    $live[1]['ACTIVE'] = false;   // на портале статью выключили вручную
    $plan = Items::plan($want, $live, $key, false);
    assertSame([], $plan['ops'], 'правка на портале без --update не затирается');
    assertTrue(str_contains(implode(' ', $plan['notes']), 'отличиями'), 'отличие — замечание');
    $update = Items::plan($want, $live, $key, true)['ops'];
    assertSame([['op' => 'update', 'id' => 8, 'values' => ['ACTIVE' => true]]], $update);
    $live[] = ['id' => 9] + $want[0];
    assertTrue((bool) Items::plan($want, $live, $key, false)['errors'], 'дубли на портале — ошибка');
});

test('Поле-список: значения по коду; удаление поля по пометке delete', function () {
    $spec = sampleSpec();
    $type = $spec['smart_processes']['TEST_ARTICLES'];
    assertSame([['code' => 'INCOME', 'value' => 'Доход'], ['code' => 'EXPENSE', 'value' => 'Расход']], $type['fields']['KIND']['items']);
    assertSame(['OLD_NOTE'], $type['remove_fields']);
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops'], 'поля OLD_NOTE на портале нет — удалять нечего');
    $portal['smart_processes']['TEST_ARTICLES']['fields']['OLD_NOTE'] = ['label' => 'Старое', 'type' => 'string',
        'required' => false, 'multiple' => false, 'settings' => []];
    $portal['smart_processes']['TEST_ARTICLES']['fields']['KIND']['items'][] = ['code' => 'OTHER', 'value' => 'Прочее'];
    $portal['smart_processes']['TEST_ARTICLES']['fields']['KIND']['items'][0]['value'] = 'Поступление';
    $diff = Diff::compute($spec, $portal);
    assertSame(['field.update:TEST_ARTICLES:KIND', 'field.delete:TEST_ARTICLES:OLD_NOTE'], opNames($diff['ops']));
    assertTrue(str_contains(implode(' ', $diff['notes']), 'OTHER'), 'чужое значение списка — замечание, не удаление');
    $again = Spec::normalize(Spec::parse(Spec::dump(Spec::toDocument($spec)), 'yaml'));
    assertSame($spec, $again, 'пометка delete переживает запись в файл');
    assertThrows(fn () => specFromYaml("smart_processes:\n  X_T:\n    title: X\n    fields:\n      K: {label: K, type: enumeration}\n"), 'items');
});

test('Импорт: после записи — сброс отложенного индекса поиска (иначе элементы не находит поле-привязка)', function () {
    $code = file_get_contents(dirname(__DIR__) . '/remote/items.php');
    $write = substr($code, strpos($code, '$context = new'));
    preg_match_all('/(\S+)\s*\n\s*portal_out\(/', $write, $m);
    assertTrue(count($m[1]) >= 2, 'в записи два выхода: ошибка и успех');
    foreach ($m[1] as $before) {
        assertSame('portal_flush_search_index();', $before, 'перед каждым portal_out записи — сброс индекса');
    }
});

/** Справочник со ссылкой на справочник категорий (поле crm на один тип). */
function linkedArticleType(array $link = ['TEST_CATEGORIES']): array
{
    return ['fields' => ['CATEGORY_REF' => ['label' => 'Категория', 'type' => 'crm', 'required' => false, 'multiple' => false,
        'link' => $link, 'settings' => []]]];
}

test('Импорт: поле-привязка — значение по названию элемента одного связанного типа', function () {
    $items = Items::normalize([['TITLE' => 'Аренда', 'CATEGORY_REF' => ' Офис ']], linkedArticleType(), ['TITLE'], 'T');
    assertSame(['TITLE' => 'Аренда', 'CATEGORY_REF' => 'Офис'], $items[0]);
    assertThrows(fn () => Items::normalize([['TITLE' => 'x', 'CATEGORY_REF' => 'Офис']],
        linkedArticleType(['TEST_CATEGORIES', 'TEST_PROJECTS']), ['TITLE'], 'T'), 'привязку к одному типу');
});

test('Импорт: поле-привязка — название ищется в связанном типе; нет или два одинаковых — ошибка', function () {
    $links = ['CATEGORY_REF' => ['process' => 'TEST_CATEGORIES', 'titles' => ['офис' => ['Офис'], 'связь' => ['Связь', 'СВЯЗЬ']]]];
    $want = Items::normalize([['TITLE' => 'Аренда', 'CATEGORY_REF' => 'офис'], ['TITLE' => 'Без', 'CATEGORY_REF' => '']],
        linkedArticleType(), ['TITLE'], 'T');
    $live = [['id' => 1, 'TITLE' => 'Аренда', 'CATEGORY_REF' => ''], ['id' => 2, 'TITLE' => 'Без', 'CATEGORY_REF' => '']];
    $plan = Items::plan($want, $live, ['TITLE'], true, $links);
    assertSame([], $plan['errors']);
    assertSame([['op' => 'update', 'id' => 1, 'values' => ['CATEGORY_REF' => 'Офис']]], $plan['ops'], 'название — как на портале');
    $live[0]['CATEGORY_REF'] = 'Офис';
    assertSame([], Items::plan($want, $live, ['TITLE'], true, $links)['ops'], 'повторно — изменений нет');
    $bad = Items::normalize([['TITLE' => 'А', 'CATEGORY_REF' => 'Связь'], ['TITLE' => 'Б', 'CATEGORY_REF' => 'Нет такой']],
        linkedArticleType(), ['TITLE'], 'T');
    $errors = implode("\n", Items::plan($bad, [], ['TITLE'], true, $links)['errors']);
    assertTrue(str_contains($errors, '«Связь» — в TEST_CATEGORIES 2 элемента'), $errors);
    assertTrue(str_contains($errors, '«Нет такой» — нет в TEST_CATEGORIES'), $errors);
});

/** Проекты: дата, деньги, множественный список. */
function projectType(): array
{
    $f = fn (string $type, bool $multiple = false, array $items = []) => ['label' => 'x', 'type' => $type, 'required' => false,
        'multiple' => $multiple, 'settings' => []] + ($items ? ['items' => $items] : []);
    return ['fields' => [
        'DEADLINE' => $f('date'),
        'AMOUNT' => $f('money'),
        'EXECUTOR' => $f('enumeration', true, [['code' => 'ESK', 'value' => 'ЭСК'], ['code' => 'VAST', 'value' => 'Vast']]),
        'PM' => $f('employee'),
        'TAGS' => $f('string', true),
    ]];
}

test('Импорт: дата — к Y-m-d, деньги — «сумма|ВАЛЮТА» с копейками, множественный список — коды по порядку списка', function () {
    $items = Items::normalize([
        ['TITLE' => 'А', 'DEADLINE' => '31.12.2027', 'AMOUNT' => '5 537 299 797|KZT', 'EXECUTOR' => 'Vast; ЭСК'],
        ['TITLE' => 'Б', 'DEADLINE' => '2026-12-31', 'AMOUNT' => '4130421908.2799993|kzt', 'EXECUTOR' => 'ESK'],
        ['TITLE' => 'В', 'DEADLINE' => '', 'AMOUNT' => '', 'EXECUTOR' => ''],
    ], projectType(), ['TITLE'], 'T');
    assertSame(['TITLE' => 'А', 'DEADLINE' => '2027-12-31', 'AMOUNT' => '5537299797.00|KZT', 'EXECUTOR' => ['ESK', 'VAST']], $items[0]);
    assertSame(['TITLE' => 'Б', 'DEADLINE' => '2026-12-31', 'AMOUNT' => '4130421908.28|KZT', 'EXECUTOR' => ['ESK']], $items[1]);
    assertSame(['TITLE' => 'В', 'DEADLINE' => '', 'AMOUNT' => '', 'EXECUTOR' => []], $items[2]);
});

test('Импорт: неверная дата, деньги без валюты, множественное поле не-список, сотрудник — ошибки', function () {
    $type = projectType();
    assertThrows(fn () => Items::normalize([['TITLE' => 'А', 'DEADLINE' => '31.02.2027']], $type, ['TITLE'], 'T'), 'дата');
    assertThrows(fn () => Items::normalize([['TITLE' => 'А', 'AMOUNT' => '100']], $type, ['TITLE'], 'T'), 'валюта');
    assertThrows(fn () => Items::normalize([['TITLE' => 'А', 'AMOUNT' => 'сто|KZT']], $type, ['TITLE'], 'T'), 'сумма');
    assertThrows(fn () => Items::normalize([['TITLE' => 'А', 'TAGS' => 'x']], $type, ['TITLE'], 'T'), 'множественное');
    assertThrows(fn () => Items::normalize([['TITLE' => 'А', 'PM' => 'x']], $type, ['TITLE'], 'T'), 'тип employee');
});

test('Импорт: деньги и множественный список с портала — без отличий при повторном запуске', function () {
    $want = Items::normalize([['TITLE' => 'А', 'AMOUNT' => '100|KZT', 'EXECUTOR' => 'ЭСК;Vast']], projectType(), ['TITLE'], 'T');
    $live = [['id' => 3, 'TITLE' => 'А', 'AMOUNT' => '100.00|KZT', 'EXECUTOR' => ['ESK', 'VAST']]];
    assertSame([], Items::plan($want, $live, ['TITLE'], false)['ops']);
});

test('Импорт: --skip-required доходит до операции ядра (disableCheckRequiredUserFields)', function () {
    $code = file_get_contents(dirname(__DIR__) . '/remote/items.php');
    assertTrue(str_contains($code, "portal_input('skip_required'"), 'флаг читается на сервере');
    assertTrue(str_contains($code, 'disableCheckRequiredUserFields()'), 'и выключает проверку обязательных своих полей');
});
