<?php
/** Спецификация: чтение, проверка, канонический вид, запись обратно. */

declare(strict_types=1);

test('Спецификация: пример читается, разделы приведены к канону', function () {
    $spec = sampleSpec();
    assertSame(['base' => 'KZT', 'list' => ['KZT', 'USD']], $spec['currencies']);
    assertSame(['TEST_ARTICLES', 'TEST_PROJECTS', 'TEST_REQUESTS'], array_keys($spec['smart_processes']));
    $requests = $spec['smart_processes']['TEST_REQUESTS'];
    assertSame(['NEW', 'APPROVAL', 'PAID', 'SUCCESS', 'FAIL'], array_column($requests['stages'], 'code'), 'порядок стадий сохранён');
    assertSame('process', $requests['stages'][1]['semantics'], 'семантика по умолчанию');
    assertSame('#00AA00', $requests['stages'][2]['color']);
    assertSame(['label' => 'Проект', 'type' => 'crm', 'required' => true, 'multiple' => false, 'link' => ['TEST_PROJECTS']],
        $requests['fields']['PROJECT']);
    assertSame(null, $spec['smart_processes']['TEST_PROJECTS']['stages'], 'стадии не заданы — не управляем');
    assertSame(['enabled' => 'Y', 'pairs' => '[{"parent":"TEST_PROJECTS","child":"TEST_REQUESTS"}]'], $spec['modules']['d16.registry']);
});

test('Спецификация: права — короткая и полная формы, умолчание «none» убирается', function () {
    $perms = sampleSpec()['crm_roles']['TEST_TREASURER']['permissions']['TEST_REQUESTS'];
    assertSame(['default' => 'all', 'stages' => []], $perms['READ']);
    assertSame(['default' => null, 'stages' => ['PAID' => 'all']], $perms['WRITE']);
    assertTrue(!isset($perms['DELETE']), 'DELETE: none — то же, что нет права');
    assertSame(['default' => null, 'stages' => ['APPROVAL' => ['PAID']]], $perms['TRANSITION']);
});

test('Спецификация: канон прав — переопределение, равное умолчанию, и inherit лишние', function () {
    $canon = Spec::canonicalPermissions(['X' => [
        'READ' => ['default' => 'all', 'stages' => ['A' => 'all', 'B' => 'none']],
        'WRITE' => ['default' => 'none', 'stages' => ['A' => 'none']],
        'TRANSITION' => ['default' => 'any', 'stages' => ['A' => 'inherit', 'B' => 'any', 'C' => ['D']]],
    ]]);
    assertSame(['default' => 'all', 'stages' => ['B' => 'none']], $canon['X']['READ']);
    assertTrue(!isset($canon['X']['WRITE']), 'всё «none» — права нет');
    assertSame(['default' => 'any', 'stages' => ['C' => ['D']]], $canon['X']['TRANSITION']);
});

test('Спецификация: ошибки собираются все сразу, с путём', function () {
    $yaml = <<<'YAML'
    smart_processes:
      T1:
        title: Т
        stages:
          - {code: NEW, name: Новые}
          - {code: SUCCESS, name: Успех, semantics: success}
          - {code: MID, name: Позже успеха}
          - {code: FAIL, name: Провал, semantics: fail}
        fields:
          F1: {label: Ф, type: string, link: [T1]}
          F2: {label: Ф, type: enum}
    groups:
      G1: {}
    extra: 1
    YAML;
    try {
        specFromYaml($yaml);
        throw new RuntimeException('ошибки не найдены');
    } catch (PortalException $e) {
        $text = implode("\n", $e->details);
        foreach (['extra: неизвестный раздел', 'MID не на месте', 'F1.link: link — только у поля типа crm',
            'F2.type: допустимые типы', 'groups.G1.name: ожидается непустая строка'] as $needle) {
            assertTrue(str_contains($text, $needle), "нет ошибки «{$needle}» в:\n{$text}");
        }
    }
});

test('Спецификация: системные стадии обязательны, NEW — первая, успешная одна', function () {
    $base = "smart_processes:\n  T1:\n    title: Т\n    stages:\n";
    assertThrows(fn () => specFromYaml($base . "      - {code: NEW, name: Н}\n      - {code: SUCCESS, name: У, semantics: success}\n"),
        'нет системной стадии FAIL', 'без FAIL');
    assertThrows(fn () => specFromYaml($base . "      - {code: A, name: А}\n      - {code: NEW, name: Н}\n"
        . "      - {code: SUCCESS, name: У, semantics: success}\n      - {code: FAIL, name: П, semantics: fail}\n"),
        'первая стадия — NEW', 'NEW не первая');
    assertThrows(fn () => specFromYaml($base . "      - {code: NEW, name: Н}\n      - {code: WIN, name: В, semantics: success}\n"
        . "      - {code: SUCCESS, name: У, semantics: success}\n      - {code: FAIL, name: П, semantics: fail}\n"),
        'успешная стадия одна', 'две успешные');
});

test('Спецификация: код, который YAML читает как булево, — ошибка с подсказкой про кавычки', function () {
    assertThrows(fn () => specFromYaml("groups:\n  ON: {name: Группа}\n"), 'в кавычки', 'ключ ON');
    $spec = specFromYaml("groups:\n  \"ON\": {name: Группа}\n");
    assertSame(['ON'], array_keys($spec['groups']), 'в кавычках — работает');
});

test('Спецификация: права ссылаются только на стадии смарт-процесса из спецификации', function () {
    $yaml = file_get_contents(__DIR__ . '/fixtures/sample.yaml');
    $broken = str_replace('stages: {PAID: all}', 'stages: {UNKNOWN: all}', $yaml);
    assertThrows(fn () => specFromYaml($broken), 'такой стадии нет в спецификации', 'стадия в правах');
    $broken = str_replace('APPROVAL: [PAID]', 'APPROVAL: [NOWHERE]', $yaml);
    assertThrows(fn () => specFromYaml($broken), 'переход разрешён в стадию, которой нет', 'цель перехода');
});

test('Спецификация: участники роли — только группы по коду; модули — только d16.*', function () {
    assertThrows(fn () => specFromYaml("crm_roles:\n  R1: {name: Р, members: [user:1]}\n"), 'group:D16_TREASURER', 'пользователь по ID');
    assertThrows(fn () => specFromYaml("modules:\n  main: {x: 1}\n"), 'только модули d16.*', 'чужой модуль');
});

test('Спецификация: воронки не поддерживаются, стадии при features.stages=false — ошибка', function () {
    assertThrows(fn () => specFromYaml("smart_processes:\n  T1: {title: Т, features: {categories: true}}\n"), 'воронки', 'categories');
    assertThrows(fn () => specFromYaml("smart_processes:\n  T1:\n    title: Т\n    features: {stages: false}\n"
        . "    stages: [{code: NEW, name: Н}, {code: SUCCESS, name: У, semantics: success}, {code: FAIL, name: П, semantics: fail}]\n"),
        'features.stages = false', 'stages=false');
});

test('Спецификация: опции модулей — строками, как их хранит Option', function () {
    assertSame('Y', Spec::optionValue(true));
    assertSame('N', Spec::optionValue(false));
    assertSame('3', Spec::optionValue(3));
    assertSame('["A","B"]', Spec::optionValue(['A', 'B']));
});

test('Спецификация: карточка — поля «показывать всегда», hidden_when_empty только из полей блока', function () {
    $card = sampleSpec()['smart_processes']['TEST_REQUESTS']['card'];
    assertSame(['INVOICE'], $card[0]['hidden_when_empty']);
    assertSame([], $card[1]['hidden_when_empty']);
    $yaml = str_replace('hidden_when_empty: [INVOICE]', 'hidden_when_empty: [INVOICE, APPROVED]',
        file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    try {
        specFromYaml($yaml);
        throw new RuntimeException('ошибка не найдена');
    } catch (PortalException $e) {
        assertSame(1, count($e->details));
        assertTrue(str_contains($e->details[0], 'card[0].hidden_when_empty[1]: ожидается поле из fields'), $e->details[0]);
    }
    // в документ (pull) пустой список не пишется
    $doc = Spec::toDocument(sampleSpec());
    assertTrue(!array_key_exists('hidden_when_empty', $doc['smart_processes']['TEST_REQUESTS']['card'][1]), 'пустой список');
    assertSame(['INVOICE'], $doc['smart_processes']['TEST_REQUESTS']['card'][0]['hidden_when_empty']);
});

test('Спецификация: карточка — своё название поля (titles) только у полей блока', function () {
    $card = sampleSpec()['smart_processes']['TEST_REQUESTS']['card'];
    assertSame(['PROJECT' => 'Объект'], $card[0]['titles']);
    assertSame([], $card[1]['titles']);
    $yaml = str_replace('titles: {PROJECT: Объект}', 'titles: {APPROVED: Итог}', file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    try {
        specFromYaml($yaml);
        throw new RuntimeException('ошибка не найдена');
    } catch (PortalException $e) {
        assertTrue(str_contains($e->details[0], 'card[0].titles.APPROVED: ожидается поле из fields'), $e->details[0]);
    }
    $doc = Spec::toDocument(sampleSpec());
    assertTrue(!array_key_exists('titles', $doc['smart_processes']['TEST_REQUESTS']['card'][1]), 'пустые titles не пишутся');
    assertSame(['PROJECT' => 'Объект'], $doc['smart_processes']['TEST_REQUESTS']['card'][0]['titles']);
});

test('Спецификация: запись обратно (pull) и повторное чтение дают тот же канон', function () {
    $spec = sampleSpec();
    $text = Spec::dump(Spec::toDocument($spec));
    $again = Spec::normalize(Spec::parse($text, 'yaml'));
    // опции модулей после записи — строки; канон тот же
    assertSame($spec, $again);
});

test('pull: снимок портала читается как спецификация и не даёт изменений', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['groups']['OTHER'] = ['name' => 'Чужая', 'description' => '', 'members' => 4];
    $pulled = Spec::normalize(Spec::parse(Spec::dump(Spec::fromLive($portal)), 'yaml'));
    assertTrue(isset($pulled['groups']['OTHER']), 'без спецификации — всё с кодами');
    assertTrue(!isset($pulled['groups']['TEST_APPROVERS']['members']), 'состав группы не попадает в спецификацию');
    assertSame('#ACE9FB', $pulled['smart_processes']['TEST_REQUESTS']['stages'][1]['color'], 'цвет стадии — из портала');
    assertSame([], Diff::compute($pulled, $portal)['ops'], 'снимок совпадает с порталом');
    $only = Spec::normalize(Spec::parse(Spec::dump(Spec::fromLive($portal, $spec)), 'yaml'));
    assertTrue(!isset($only['groups']['OTHER']), 'со спецификацией — только её коды');
});

test('Спецификация: JSON читается так же, как YAML', function () {
    $spec = sampleSpec();
    $json = json_encode(Spec::toDocument($spec), JSON_UNESCAPED_UNICODE);
    assertSame($spec, Spec::normalize(Spec::parse((string) $json, 'json')));
});

test('pull: невыразимое в спецификации пропускается с замечанием, остальное читается', function () {
    // Стенд: системные типы (BX_SMART_*) с воронками и своими стадиями, роли с участниками-группами без кода
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['BX_SMART_INVOICE'] = ['title' => 'Счета', 'features' => ['categories' => true, 'stages' => true],
        'stages' => [['code' => 'N', 'name' => 'Новый', 'semantics' => 'process', 'color' => '#39A8EF', 'items' => 0],
            ['code' => 'P', 'name' => 'Оплачен', 'semantics' => 'success', 'color' => '#7BD500', 'items' => 0]],
        'fields' => [], 'card' => null];
    $portal['crm_roles']['ADMIN'] = ['name' => 'Администратор', 'members' => ['raw:G1'],
        'permissions' => ['DEAL' => ['READ' => ['default' => 'all', 'stages' => []]]]];
    $result = Spec::expressible(Spec::fromLive($portal));
    $pulled = Spec::normalize(Spec::parse(Spec::dump($result['document']), 'yaml'));
    assertTrue(!isset($pulled['smart_processes']['BX_SMART_INVOICE']), 'тип с воронками пропущен');
    assertTrue(!isset($pulled['crm_roles']['ADMIN']), 'роль с участником не по коду пропущена — иначе apply его отвяжет');
    assertTrue(isset($pulled['smart_processes']['TEST_REQUESTS']), 'остальное на месте');
    assertSame(['crm_roles.ADMIN', 'smart_processes.BX_SMART_INVOICE'], array_keys($result['skipped']));
    assertSame([], Diff::compute($pulled, $portal)['ops'], 'снимок совпадает с порталом');
});

test('Права: TRANSITION blocked — умолчание ядра, как none у уровней (строку «-» ядро не хранит)', function () {
    $a = specFromYaml("crm_roles:\n  R_ONE:\n    name: R\n    permissions:\n      DEAL: {READ: all, TRANSITION: {default: blocked, stages: {NEW: [WON], LOSE: blocked}}}\n");
    $b = specFromYaml("crm_roles:\n  R_ONE:\n    name: R\n    permissions:\n      DEAL: {READ: all, TRANSITION: {stages: {NEW: [WON]}}}\n");
    assertSame($b['crm_roles'], $a['crm_roles']);
    $c = specFromYaml("crm_roles:\n  R_ONE:\n    name: R\n    permissions:\n      DEAL: {READ: all, TRANSITION: blocked}\n");
    assertSame(['DEAL' => ['READ' => ['default' => 'all', 'stages' => []]]], $c['crm_roles']['R_ONE']['permissions']);
});

test('Спецификация: плейсхолдеры в опциях модулей проверяются по кодам спецификации', function () {
    $yaml = "smart_processes:\n  P_PAY: {title: Платежи, features: {stages: false}, fields: {PROJECT: {label: Проект, type: string}}}\n"
        . "modules:\n  d16.approval:\n    types: [{entityTypeId: \"{{smart:%s}}\", headerFields: [\"{{field:%s}}\"]}]\n";
    specFromYaml(sprintf($yaml, 'P_PAY', 'P_PAY/PROJECT'));
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'P_NONE', 'P_PAY/PROJECT')), '{{smart:P_NONE}} — нет такого смарт-процесса', 'тип');
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'P_PAY', 'P_PAY/NOPE')), '{{field:P_PAY/NOPE}} — у P_PAY нет поля NOPE', 'поле');
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'P_PAY', 'PROJECT')), 'поле — с кодом смарт-процесса', 'без процесса');
    assertThrows(fn () => specFromYaml(sprintf(str_replace('{{smart:%s}}', '{{group:P_PAY}}', $yaml), 'P_PAY/PROJECT')),
        'есть только {{smart:КОД}}, {{field:КОД/ПОЛЕ}} и {{stage:КОД/СТАДИЯ}}', 'чужой вид');
});

test('Спецификация: {{stage:КОД/СТАДИЯ}} в опции модуля — стадия из спецификации процесса', function () {
    $yaml = "smart_processes:
  P_REG:
    title: Реестры
    stages: [{code: NEW, name: Новые}, {code: PAID, name: Оплачено}, {code: SUCCESS, name: Успех, semantics: success}, {code: FAIL, name: Провал, semantics: fail}]
"
        . "modules:
  d16.registry:
    pairs: [{parentStages: {PAID: \"{{stage:%s}}\"}}]
";
    specFromYaml(sprintf($yaml, 'P_REG/PAID'));
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'P_REG/LOST')), '{{stage:P_REG/LOST}} — у P_REG нет стадии LOST', 'стадия');
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'PAID')), 'стадия — с кодом смарт-процесса', 'без процесса');
    assertThrows(fn () => specFromYaml(sprintf($yaml, 'P_NONE/PAID')), '{{stage:P_NONE/PAID}} — нет такого смарт-процесса', 'процесс');
});

test('Спецификация: required_from — стадия процесса, не «провал», не вместе с required', function () {
    $yaml = file_get_contents(__DIR__ . '/fixtures/sample.yaml');
    $with = fn (string $attrs) => str_replace('APPROVED: {label: Согласовано, type: boolean}',
        "APPROVED: {label: Согласовано, type: boolean, {$attrs}}", $yaml);
    $spec = specFromYaml($with('required_from: PAID'));
    assertSame('PAID', $spec['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['required_from']);
    assertTrue(!array_key_exists('required_from', $spec['smart_processes']['TEST_REQUESTS']['fields']['INVOICE']),
        'не задано — ключа нет');
    assertThrows(fn () => specFromYaml($with('required_from: NOWHERE')), 'required_from', 'нет стадии');
    assertThrows(fn () => specFromYaml($with('required_from: FAIL')), 'провал', 'стадия провала');
    assertThrows(fn () => specFromYaml($with('required: true, required_from: PAID')), 'required_from', 'вместе с required');
});

test('Спецификация: visible_to — список group:<код>, отсортирован', function () {
    $yaml = file_get_contents(__DIR__ . '/fixtures/sample.yaml');
    $with = fn (string $attrs) => str_replace('APPROVED: {label: Согласовано, type: boolean}',
        "APPROVED: {label: Согласовано, type: boolean, {$attrs}}", $yaml);
    $spec = specFromYaml($with('visible_to: [group:Z_GROUP, group:TEST_APPROVERS]'));
    assertSame(['group:TEST_APPROVERS', 'group:Z_GROUP'], $spec['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['visible_to']);
    assertThrows(fn () => specFromYaml($with('visible_to: group:TEST_APPROVERS')), 'visible_to', 'не список');
    assertThrows(fn () => specFromYaml($with('visible_to: [U1]')), 'visible_to', 'не группа');
});

/** Две стадийные спецификации: процессы A и B; $a, $b — строки стадий. */
function kindsYaml(string $a, string $b): string
{
    return "smart_processes:\n  T_A:\n    title: А\n    stages:\n{$a}  T_B:\n    title: Б\n    stages:\n{$b}";
}

test('Стадии: тип задаёт цвет из палитры, success и fail — и семантику', function () {
    $spec = specFromYaml(kindsYaml(
        "      - {code: NEW, name: Новые, kind: start}\n      - {code: REWORK, name: На доработке, kind: rework}\n"
        . "      - {code: SUCCESS, name: Успех, kind: success}\n      - {code: FAIL, name: Провал, kind: fail}\n",
        "      - {code: NEW, name: Новые, kind: start}\n      - {code: SUCCESS, name: Успех, semantics: success, kind: success}\n"
        . "      - {code: FAIL, name: Провал, kind: fail}\n"));
    $stages = array_column($spec['smart_processes']['T_A']['stages'], null, 'code');
    assertSame(PortalModel::STAGE_KINDS['start'], $stages['NEW']['color']);
    assertSame(PortalModel::STAGE_KINDS['rework'], $stages['REWORK']['color']);
    assertSame('success', $stages['SUCCESS']['semantics'], 'семантика из типа');
    assertSame('fail', $stages['FAIL']['semantics'], 'семантика из типа');
    assertTrue(!isset($stages['NEW']['kind']), 'kind не уходит в операции — только цвет');
});

test('Стадии: тип против семантики, тип вместе с цветом, неизвестный тип — ошибки', function () {
    $stages = "      - {code: NEW, name: Новые, kind: start}\n      - {code: PAID, name: Оплачено, kind: success}\n"
        . "      - {code: SUCCESS, name: Успех, kind: success}\n      - {code: FAIL, name: Провал, semantics: fail, kind: rework}\n";
    assertThrows(fn () => specFromYaml(kindsYaml($stages, "      - {code: NEW, name: Новые, kind: start}\n"
        . "      - {code: SUCCESS, name: Успех, kind: success}\n      - {code: FAIL, name: Провал, kind: fail}\n")),
        'T_A.stages[3].kind: тип rework — у стадии с семантикой process, а здесь fail');
    assertThrows(fn () => specFromYaml(kindsYaml("      - {code: NEW, name: Новые, kind: start, color: '#FF0000'}\n"
        . "      - {code: SUCCESS, name: Успех, kind: success}\n      - {code: FAIL, name: Провал, kind: fail}\n",
        "      - {code: NEW, name: Новые, kind: nope}\n      - {code: SUCCESS, name: Успех, kind: success}\n"
        . "      - {code: FAIL, name: Провал, kind: fail}\n")), 'T_A.stages[0].color: цвет задаёт тип стадии');
    assertThrows(fn () => specFromYaml(kindsYaml("      - {code: NEW, name: Новые, kind: nope}\n"
        . "      - {code: SUCCESS, name: Успех, kind: success}\n      - {code: FAIL, name: Провал, kind: fail}\n",
        "      - {code: NEW, name: Новые, kind: start}\n      - {code: SUCCESS, name: Успех, kind: success}\n"
        . "      - {code: FAIL, name: Провал, kind: fail}\n")), 'T_A.stages[0].kind: допустимо: start, wait');
});

test('Стадии: размечены типом — во всей спецификации; стадия без типа в другом процессе — ошибка', function () {
    assertThrows(fn () => specFromYaml(kindsYaml(
        "      - {code: NEW, name: Новые, kind: start}\n      - {code: SUCCESS, name: Успех, kind: success}\n"
        . "      - {code: FAIL, name: Провал, kind: fail}\n",
        "      - {code: NEW, name: Новые}\n      - {code: SUCCESS, name: Успех, semantics: success}\n"
        . "      - {code: FAIL, name: Провал, semantics: fail, kind: fail}\n")),
        'T_B.stages[0].kind: в спецификации стадии размечены типом');
    // без типов вовсе — по-старому, цвет не управляется
    $spec = specFromYaml(kindsYaml("      - {code: NEW, name: Новые}\n      - {code: SUCCESS, name: Успех, semantics: success}\n"
        . "      - {code: FAIL, name: Провал, semantics: fail}\n", "      - {code: NEW, name: Новые}\n"
        . "      - {code: SUCCESS, name: Успех, semantics: success}\n      - {code: FAIL, name: Провал, semantics: fail}\n"));
    assertTrue(!isset($spec['smart_processes']['T_A']['stages'][0]['color']), 'без типа цвет не задан');
});

test('Права: HIDE_SUM — «Просмотр суммы на стадиях канбана», да/нет со стадиями; none — умолчание ядра', function () {
    $spec = specFromYaml("crm_roles:\n  R_ONE:\n    name: R\n    permissions:\n"
        . "      DEAL: {READ: all, HIDE_SUM: {default: all, stages: {LOSE: none, WON: all}}}\n      LEAD: {READ: all, HIDE_SUM: none}\n");
    $perms = $spec['crm_roles']['R_ONE']['permissions'];
    assertSame(['default' => 'all', 'stages' => ['LOSE' => 'none']], $perms['DEAL']['HIDE_SUM']);
    assertTrue(!isset($perms['LEAD']['HIDE_SUM']), 'HIDE_SUM: none — то же, что нет права (ядро: getDefaultAttribute = NONE)');
    try {
        specFromYaml("crm_roles:\n  R_ONE:\n    name: R\n    permissions:\n      DEAL: {HIDE_SUM: self}\n");
        throw new RuntimeException('ошибка не найдена');
    } catch (PortalException $e) {
        assertTrue(str_contains(implode("\n", $e->details), 'crm_roles.R_ONE.permissions.DEAL.HIDE_SUM.default: уровень: none, all'),
            'у HIDE_SUM только none и all: ' . implode("\n", $e->details));
    }
});
