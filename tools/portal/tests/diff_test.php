<?php
/** Сравнение спецификации с порталом: какие операции, ошибки и замечания получаются. */

declare(strict_types=1);

test('План: на пустом портале — «создать всё», в порядке зависимостей', function () {
    $diff = Diff::compute(sampleSpec(), emptyPortal());
    assertSame([], $diff['errors']);
    $names = opNames($diff['ops']);
    $expected = [
        'currency.add::KZT', 'currency.base::KZT',
        'group.create::TEST_APPROVERS',
        'type.create::TEST_ARTICLES', 'type.create::TEST_PROJECTS',
        'type.create::TEST_REQUESTS',
        'field.create:TEST_ARTICLES:ACTIVE', 'field.create:TEST_ARTICLES:CATEGORY', 'field.create:TEST_ARTICLES:KIND',
        'field.create:TEST_PROJECTS:MANAGER',
        'stage.update:TEST_REQUESTS:NEW', 'stage.create:TEST_REQUESTS:APPROVAL', 'stage.create:TEST_REQUESTS:PAID',
        'stage.update:TEST_REQUESTS:SUCCESS', 'stage.update:TEST_REQUESTS:FAIL',
        'stage.delete:TEST_REQUESTS:PREPARATION', 'stage.delete:TEST_REQUESTS:CLIENT',
        'stages.order:TEST_REQUESTS:',
        'field.create:TEST_REQUESTS:APPROVED', 'field.create:TEST_REQUESTS:INVOICE', 'field.create:TEST_REQUESTS:PROJECT',
        'card.set:TEST_REQUESTS:', 'required.set:TEST_REQUESTS:',
        'role.set::TEST_TREASURER',
        'option.set:d16.registry:enabled', 'option.set:d16.registry:pairs',
    ];
    assertSame($expected, $names);
    assertTrue(in_array('группа TEST_APPROVERS будет пустой: состав заводит человек', $diff['notes'], true), 'замечание о пустой группе');
    assertTrue(str_contains(implode("\n", $diff['notes']), 'валюты на портале не из спецификации (не удаляю): EUR, RUB'), 'лишние валюты');
});

test('План: тип создаётся раньше поля, которое на него ссылается, даже если он позже по алфавиту', function () {
    $spec = specFromYaml("smart_processes:\n  A_PAYMENTS:\n    title: Платежи\n    features: {stages: false}\n"
        . "    fields:\n      PROJECT: {label: Проект, type: crm, link: [Z_PROJECTS]}\n"
        . "  Z_PROJECTS: {title: Проекты, features: {stages: false}}\n");
    $names = opNames(Diff::compute($spec, emptyPortal([]))['ops']);
    assertSame(['type.create::A_PAYMENTS', 'type.create::Z_PROJECTS', 'field.create:A_PAYMENTS:PROJECT'], $names);
});

test('План: портал совпадает со спецификацией — изменений нет (второй apply)', function () {
    $spec = sampleSpec();
    $diff = Diff::compute($spec, portalFromSpec($spec));
    assertSame([], $diff['ops']);
    assertSame([], $diff['errors']);
});

test('План: стадии — переименование, лишняя пустая удаляется, лишняя с элементами — ошибка', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $stages = &$portal['smart_processes']['TEST_REQUESTS']['stages'];
    $stages[1]['name'] = 'Старое имя';
    array_splice($stages, 2, 0, [['code' => 'EMPTY', 'name' => 'Пустая', 'semantics' => 'process', 'color' => '#ACE9FB', 'items' => 0],
        ['code' => 'BUSY', 'name' => 'Занятая', 'semantics' => 'process', 'color' => '#ACE9FB', 'items' => 3]]);
    unset($stages);
    $diff = Diff::compute($spec, $portal);
    assertSame(['stage.update:TEST_REQUESTS:APPROVAL', 'stage.delete:TEST_REQUESTS:EMPTY'], opNames($diff['ops']));
    assertSame('Старое имя', $diff['ops'][0]['was']['name']);
    assertTrue(str_contains($diff['errors'][0] ?? '', 'стадия BUSY «Занятая» не из спецификации, в ней элементов: 3'), 'ошибка про BUSY');
});

test('План: другой порядок стадий — одна операция порядка', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $stages = &$portal['smart_processes']['TEST_REQUESTS']['stages'];
    [$stages[1], $stages[2]] = [$stages[2], $stages[1]];
    unset($stages);
    $diff = Diff::compute($spec, $portal);
    assertSame(['stages.order:TEST_REQUESTS:'], opNames($diff['ops']));
    assertSame(['NEW', 'APPROVAL', 'PAID', 'SUCCESS', 'FAIL'], $diff['ops'][0]['order']);
});

test('План: цвет стадии сравнивается, только если задан в спецификации', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['stages'][2]['color'] = '#FF0000';   // PAID, цвет задан
    $portal['smart_processes']['TEST_REQUESTS']['stages'][1]['color'] = '#FF0000';   // APPROVAL, цвет не задан
    assertSame(['stage.update:TEST_REQUESTS:PAID'], opNames(Diff::compute($spec, $portal)['ops']));
});

test('План: поле — подпись и обязательность меняются, тип и множественность — ошибка', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $fields = &$portal['smart_processes']['TEST_REQUESTS']['fields'];
    $fields['INVOICE']['label'] = 'Счёт';
    $fields['INVOICE']['required'] = false;
    $fields['APPROVED']['type'] = 'string';
    $fields['PROJECT']['multiple'] = true;
    $fields['LEGACY'] = ['label' => 'Старое', 'type' => 'string', 'required' => false, 'multiple' => false, 'settings' => []];
    unset($fields);
    $diff = Diff::compute($spec, $portal);
    assertSame(['field.update:TEST_REQUESTS:INVOICE'], opNames($diff['ops']));
    assertSame(['label', 'required'], $diff['ops'][0]['changes']);
    assertSame('file', $diff['ops'][0]['field_type'], 'тип поля в операции не затирается кодом процесса');
    $errors = implode("\n", $diff['errors']);
    assertTrue(str_contains($errors, 'APPROVED: тип поля на портале string, в спецификации boolean'), 'ошибка типа');
    assertTrue(str_contains($errors, 'PROJECT: множественность поля не меняется'), 'ошибка множественности');
    assertTrue(str_contains(implode("\n", $diff['notes']), 'TEST_REQUESTS: поля на портале не из спецификации (не удаляю): LEGACY'), 'лишнее поле');
});

test('План: settings поля сравниваются по ключам из спецификации', function () {
    $yaml = str_replace('APPROVED: {label: Согласовано, type: boolean}',
        "APPROVED: {label: Согласовано, type: boolean, settings: {DISPLAY: CHECKBOX}}", file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    $spec = specFromYaml($yaml);
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['settings'] = ['DISPLAY' => 'CHECKBOX', 'DEFAULT_VALUE' => 0];
    assertSame([], Diff::compute($spec, $portal)['ops'], 'лишние ключи портала не в счёт');
    $portal['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['settings']['DISPLAY'] = 'DROPDOWN';
    assertSame(['settings.DISPLAY'], Diff::compute($spec, $portal)['ops'][0]['changes']);
});

test('План: привязка к неизвестному смарт-процессу — ошибка', function () {
    $yaml = str_replace('link: [TEST_PROJECTS]', 'link: [NOWHERE, CONTACT]', file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    $diff = Diff::compute(specFromYaml($yaml), emptyPortal());
    assertSame(1, count($diff['errors']));
    assertTrue(str_contains($diff['errors'][0], 'привязка к NOWHERE'), 'NOWHERE');
});

test('План: карточка по спецификации целиком; не задана — не трогаем', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['card'][0]['fields'] = ['TITLE', 'PROJECT'];
    $portal['smart_processes']['TEST_PROJECTS']['card'] = [['block' => 'main', 'title' => 'Ручная', 'fields' => ['TITLE'],
        'hidden_when_empty' => []]];
    assertSame(['card.set:TEST_REQUESTS:'], opNames(Diff::compute($spec, $portal)['ops']));
});

test('План: карточка — своё название поля сравнивается и видно в плане', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['card'][0]['titles'] = [];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['card.set:TEST_REQUESTS:'], opNames($ops));
    assertTrue(str_contains(Diff::describe($ops[0]), 'PROJECT → «Объект»'), Diff::describe($ops[0]));
    assertSame([], opNames(Diff::compute($spec, portalFromSpec($spec))['ops']), 'совпадает — изменений нет');
});

test('План: карточка — «показывать всегда» сравнивается, не только состав и порядок', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    // на портале поле без флага «1» (как после ручной правки или старого card.set) — пустое скрыто
    $portal['smart_processes']['TEST_REQUESTS']['card'][1]['hidden_when_empty'] = ['APPROVED'];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['card.set:TEST_REQUESTS:'], opNames($ops));
    assertSame([], $ops[0]['blocks'][1]['hidden_when_empty']);
    assertTrue(str_contains(Diff::describe($ops[0]), 'пустые скрыты: INVOICE'), Diff::describe($ops[0]));
    // а исключение из спецификации на портале снято — тоже расхождение
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['card'][0]['hidden_when_empty'] = [];
    assertSame(['card.set:TEST_REQUESTS:'], opNames(Diff::compute($spec, $portal)['ops']));
});

test('План: возможности типа — сравниваются только названные в спецификации', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['features']['observers'] = true;
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['smart_processes']['TEST_REQUESTS']['features']['bizproc'] = false;
    $portal['smart_processes']['TEST_REQUESTS']['title'] = 'Старое';
    $op = Diff::compute($spec, $portal)['ops'][0];
    assertSame(['type.update', ['bizproc' => true]], [$op['op'], $op['features']]);
});

test('План: роль — права, участники и название сравниваются целиком', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['crm_roles']['TEST_TREASURER']['permissions']['TEST_REQUESTS']['READ']['default'] = 'self';
    $portal['crm_roles']['TEST_TREASURER']['members'] = [];
    $op = Diff::compute($spec, $portal)['ops'][0];
    assertSame(['role.set', false, ['members', 'permissions']], [$op['op'], $op['create'], $op['changes']]);
});

test('План: роль ссылается на группу и сущность, которых нет, — ошибки', function () {
    $yaml = file_get_contents(__DIR__ . '/fixtures/sample.yaml');
    $yaml = str_replace('members: [group:TEST_APPROVERS]', 'members: [group:NO_SUCH_GROUP]', $yaml);
    $yaml = str_replace("      TEST_REQUESTS:\n        READ: all", "      DEAL_C3:\n        READ: all\n      TEST_REQUESTS:\n        READ: all", $yaml);
    $errors = implode("\n", Diff::compute(specFromYaml($yaml), emptyPortal())['errors']);
    assertTrue(str_contains($errors, 'группы NO_SUCH_GROUP нет'), "группа:\n{$errors}");
    assertTrue(str_contains($errors, 'права на DEAL_C3 — нет такого смарт-процесса'), "сущность:\n{$errors}");
});

test('План: модуль не установлен — ошибка; опция отличается — одна операция', function () {
    $spec = sampleSpec();
    $diff = Diff::compute($spec, emptyPortal([]));
    assertTrue(str_contains(implode("\n", $diff['errors']), 'модуль d16.registry не установлен'), 'не установлен');
    $portal = portalFromSpec($spec);
    $portal['modules']['d16.registry']['options']['enabled'] = 'N';
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['option.set:d16.registry:enabled'], opNames($ops));
    assertSame('N', $ops[0]['was']);
});

test('План: имя опции модуля — без учёта регистра (Option ядра хранит и отдаёт его в нижнем)', function () {
    $spec = specFromYaml("modules:\n  d16.registry:\n    companyName: Tasqaz\n");
    $portal = emptyPortal();
    $portal['modules']['d16.registry']['options']['companyname'] = 'Tasqaz';
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['modules']['d16.registry']['options']['companyname'] = 'Другое';
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['option.set:d16.registry:companyName'], opNames($ops));
    assertSame('Другое', $ops[0]['was']);
});

test('План: группа — переименование и замечание о пустом составе', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['groups']['TEST_APPROVERS']['name'] = 'Старое';
    $portal['groups']['TEST_APPROVERS']['members'] = 0;
    $diff = Diff::compute($spec, $portal);
    assertSame(['group.update::TEST_APPROVERS'], opNames($diff['ops']));
    assertTrue(str_contains(implode("\n", $diff['notes']), 'группа TEST_APPROVERS пуста'), 'пустая группа');
});

test('План: системная группа мастера установки (код с _s1) — переименование без префикса компании', function () {
    $spec = specFromYaml("groups:\n  EMPLOYEES_s1:\n    name: Сотрудники\n    description: Все сотрудники компании.\n");
    $portal = emptyPortal();
    $portal['groups']['EMPLOYEES_s1'] = ['name' => 'Компания: Сотрудники', 'description' => 'Все сотрудники компании.', 'members' => 3];
    $diff = Diff::compute($spec, $portal);
    assertSame(['group.update::EMPLOYEES_s1'], opNames($diff['ops']));
    assertSame('Компания: Сотрудники', $diff['ops'][0]['was']['name']);
});

test('Валюта: формат классификатора «#VALUE#» → хранимый «#»', function () {
    assertSame('# тенге', PortalModel::currencyFormat('#VALUE# тенге'));
    assertSame('&#165;#', PortalModel::currencyFormat('&#165;#VALUE#'));
    assertSame('# тенге', PortalModel::currencyFormat('# тенге'));   // уже верный — без изменений
});

test('План: формат валюты с «#VALUE#» на портале — расхождение, apply чинит; верный — тишина', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['currencies']['formats'] = ['KZT' => ['en' => '&#8376;#', 'ru' => '#VALUE# тенге'],
        'USD' => ['en' => '$#', 'ru' => '$#'], 'BYN' => ['ru' => '#VALUE# руб.']];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['currency.format::KZT'], opNames($ops));   // BYN не из спецификации — не трогаем
    assertSame(['ru' => '# тенге'], $ops[0]['formats']);
    assertTrue(str_contains(Diff::describe($ops[0]), 'ru «#VALUE# тенге» → «# тенге»'), Diff::describe($ops[0]));
    $portal['currencies']['formats']['KZT']['ru'] = '# тенге';
    assertSame([], Diff::compute($spec, $portal)['ops']);
    // pull: форматы — служебное, в документ не попадают
    assertSame(['base' => 'KZT', 'list' => ['KZT', 'USD']], Spec::fromLive($portal)['currencies']);
});

test('План: отпечаток стабилен и меняется вместе с планом', function () {
    $a = Diff::compute(sampleSpec(), emptyPortal())['ops'];
    $b = Diff::compute(sampleSpec(), emptyPortal())['ops'];
    assertSame(Diff::fingerprint($a), Diff::fingerprint($b));
    $portal = emptyPortal();
    $portal['currencies']['list'][] = 'KZT';
    assertTrue(Diff::fingerprint(Diff::compute(sampleSpec(), $portal)['ops']) !== Diff::fingerprint($a), 'другой план — другой отпечаток');
    assertSame(12, strlen(Diff::fingerprint($a)));
});

test('План: у каждой операции — строка для человека', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['groups']['TEST_APPROVERS']['name'] = 'Старое';
    $portal['smart_processes']['TEST_REQUESTS']['title'] = 'Старое';
    $portal['smart_processes']['TEST_REQUESTS']['fields']['INVOICE']['label'] = 'Старое';
    $portal['smart_processes']['TEST_REQUESTS']['stages'][1]['name'] = 'Старое';
    $ops = array_merge(Diff::compute($spec, emptyPortal())['ops'], Diff::compute($spec, $portal)['ops']);
    $seen = [];
    foreach ($ops as $op) {
        $text = Diff::describe($op);
        assertTrue(!str_starts_with($text, '{'), "нет описания для {$op['op']}");
        $seen[$op['op']] = true;
    }
    assertSame(16, count($seen), 'покрыты все виды операций: ' . implode(', ', array_keys($seen)));
});

test('Стадия: смена семантики видна в плане (рабочая, прочитанная как провальная)', function () {
    // Стенд: StatusTable::onBeforeAdd делает FAILURE стадию без SEMANTICS с SORT после успешной
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['stages'][1]['semantics'] = 'fail';
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['stage.update:TEST_REQUESTS:APPROVAL'], opNames($ops));
    $text = Diff::describe($ops[0]);
    assertTrue(str_contains($text, '(fail → process)'), "в описании смена семантики: {$text}");
});

test('Стадии в спецификации включают их у типа: features.stages подразумевается', function () {
    // Стенд: тип создан без IS_STAGES_ENABLED — стадии записаны, но в интерфейсе выключены
    $spec = sampleSpec();
    assertSame(true, $spec['smart_processes']['TEST_REQUESTS']['features']['stages'] ?? null, 'список стадий → stages: true');
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['features']['stages'] = false;
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['type.update::TEST_REQUESTS'], opNames($ops));
});

test('Роль: права на сущность, которая уже есть в ролях портала (EVENT, CCA…), — не ошибка', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['crm_roles']['HEAD'] = ['name' => 'Руководитель', 'members' => [],
        'permissions' => ['EVENT' => ['READ' => ['default' => 'all', 'stages' => []]]]];
    $spec['crm_roles']['HEAD'] = $portal['crm_roles']['HEAD'];
    $diff = Diff::compute($spec, $portal);
    assertSame([], $diff['errors']);
    $spec['crm_roles']['HEAD']['permissions']['NO_SUCH'] = ['READ' => ['default' => 'all', 'stages' => []]];
    assertSame(1, count(Diff::compute($spec, $portal)['errors']), 'неизвестная сущность — по-прежнему ошибка');
});

test('Обязательные системные поля: добавить, снять, совпадение — без операций', function () {
    $spec = sampleSpec();
    assertSame(['OPPORTUNITY_WITH_CURRENCY'], $spec['smart_processes']['TEST_REQUESTS']['required_system']);
    assertSame(null, $spec['smart_processes']['TEST_PROJECTS']['required_system'], 'не задано — не ведётся');
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['smart_processes']['TEST_REQUESTS']['required_system'] = ['ASSIGNED_BY_ID'];
    $portal['smart_processes']['TEST_PROJECTS']['required_system'] = ['ASSIGNED_BY_ID'];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['required.set:TEST_REQUESTS:'], opNames($ops), 'у TEST_PROJECTS не задано — не трогаем');
    assertSame(['OPPORTUNITY_WITH_CURRENCY'], $ops[0]['add']);
    assertSame(['ASSIGNED_BY_ID'], $ops[0]['remove']);
});

test('Обязательные системные поля: OPPORTUNITY и UF_ — ошибка с подсказкой', function () {
    assertThrows(fn () => specFromYaml("smart_processes:
  X_TYPE:
    title: X
    required_system: [OPPORTUNITY]
"),
        'OPPORTUNITY_WITH_CURRENCY');
    assertThrows(fn () => specFromYaml("smart_processes:
  X_TYPE:
    title: X
    required_system: [UF_CRM_5_X]
"),
        'required: true');
});

test('Роль: участник — штатная группа портала с кодом в нижнем регистре (EMPLOYEES_s1)', function () {
    $spec = sampleSpec();
    $spec['crm_roles']['TEST_TREASURER']['members'] = ['group:EMPLOYEES_s1'];
    $portal = portalFromSpec(sampleSpec());
    assertSame(1, count(Diff::compute($spec, $portal)['errors']), 'группы нет на портале — ошибка');
    $portal['groups']['EMPLOYEES_s1'] = ['name' => 'Сотрудники', 'description' => '', 'members' => 40];
    $diff = Diff::compute($spec, $portal);
    assertSame([], $diff['errors']);
    assertSame(['role.set::TEST_TREASURER'], opNames($diff['ops']));
    $parsed = specFromYaml("crm_roles:
  R_ONE:
    name: R
    members: [group:EMPLOYEES_s1]
");
    assertSame(['group:EMPLOYEES_s1'], $parsed['crm_roles']['R_ONE']['members']);
});

/** Портал со смарт-процессами P_PAY (тип 5, entityTypeId 1040) и P_REG (тип 7, 1044) и модулем d16.approval. */
function approvalPortal(array $spec, ?string $option): array
{
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['P_PAY']['ids'] = ['entity_type_id' => 1040, 'type_id' => 5, 'stage_prefix' => ''];
    $portal['smart_processes']['P_REG']['ids'] = ['entity_type_id' => 1044, 'type_id' => 7, 'stage_prefix' => ''];
    $portal['modules']['d16.approval'] = ['installed' => true, 'options' => $option === null ? [] : ['types' => $option]];
    return $portal;
}

function approvalSpec(): array
{
    return specFromYaml(<<<'YAML'
smart_processes:
  P_PAY:
    title: Платежи
    features: {stages: false}
    fields:
      PROJECT: {label: Проект, type: string}
      APPROVED: {label: Согласовал, type: boolean}
  P_REG: {title: Реестры, features: {stages: false}, fields: {PLANNED: {label: Дата, type: date}}}
modules:
  d16.approval:
    types:
      - {entityTypeId: "{{smart:P_PAY}}", flagFields: ["{{field:P_PAY/APPROVED}}"],
         headerFields: ["{{field:P_PAY/PROJECT}}", OPPORTUNITY_WITH_CURRENCY], tabTitle: "Лист {{smart:P_REG}}"}
      - {entityTypeId: "{{smart:P_REG}}", headerFields: ["{{field:P_REG/PLANNED}}"]}
YAML);
}

test('План: опция модуля — коды спецификации переводятся в ID типа и UF-поля портала', function () {
    $spec = approvalSpec();
    $ops = Diff::compute($spec, approvalPortal($spec, null))['ops'];
    assertSame(['option.set:d16.approval:types'], opNames($ops));
    assertSame('[{"entityTypeId":1040,"flagFields":["UF_CRM_5_APPROVED"],"headerFields":["UF_CRM_5_PROJECT","OPPORTUNITY_WITH_CURRENCY"],'
        . '"tabTitle":"Лист 1044"},{"entityTypeId":1044,"headerFields":["UF_CRM_7_PLANNED"]}]', $ops[0]['value']);
});

test('План: опция модуля после apply — изменений нет (сравнение после перевода кодов)', function () {
    $spec = approvalSpec();
    $applied = Diff::compute($spec, approvalPortal($spec, null))['ops'][0]['value'];
    assertSame([], Diff::compute($spec, approvalPortal($spec, $applied))['ops']);
});

test('План: {{stage:КОД/СТАДИЯ}} в опции модуля → STATUS_ID стадии этого портала (префикс воронки + код)', function () {
    $spec = specFromYaml(<<<'YAML'
smart_processes:
  P_REG:
    title: Реестры
    stages: [{code: NEW, name: Новые}, {code: PAID, name: Оплачено}, {code: SUCCESS, name: Успех, semantics: success}, {code: FAIL, name: Провал, semantics: fail}]
modules:
  d16.registry:
    pairs: [{parentEntityTypeId: "{{smart:P_REG}}", parentStages: {NEW: "{{stage:P_REG/NEW}}", PAID: "{{stage:P_REG/PAID}}"}}]
YAML);
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['P_REG']['ids'] = ['entity_type_id' => 1044, 'type_id' => 7, 'stage_prefix' => 'DT1044_11:'];
    $portal['modules']['d16.registry'] = ['installed' => true, 'options' => []];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame('[{"parentEntityTypeId":1044,"parentStages":{"NEW":"DT1044_11:NEW","PAID":"DT1044_11:PAID"}}]', $ops[0]['value']);
    $portal['modules']['d16.registry']['options']['pairs'] = $ops[0]['value'];
    assertSame([], Diff::compute($spec, $portal)['ops'], 'после apply — изменений нет');
    unset($portal['smart_processes']['P_REG']['stages'][1]);
    $portal['smart_processes']['P_REG']['stages'] = array_values($portal['smart_processes']['P_REG']['stages']);
    $portal['modules']['d16.registry']['options'] = [];
    $diff = Diff::compute($spec, $portal);
    assertTrue(str_contains(implode("
", $diff['notes']), 'd16.registry: pairs — стадии P_REG/PAID ещё нет на портале'), implode("
", $diff['notes']));
});

test('План: типа или поля из опции ещё нет на портале — сравнение откладывается, не ошибка', function () {
    $spec = approvalSpec();
    $portal = approvalPortal($spec, null);
    unset($portal['smart_processes']['P_REG']['ids']);
    $diff = Diff::compute($spec, $portal);
    assertSame([], array_values(array_filter(opNames($diff['ops']), fn ($n) => str_starts_with($n, 'option.set'))));
    assertTrue(str_contains(implode("\n", $diff['notes']), 'd16.approval: types — смарт-процесса P_REG ещё нет на портале'), implode("\n", $diff['notes']));
    $portal = approvalPortal($spec, null);
    unset($portal['smart_processes']['P_PAY']['fields']['PROJECT']);
    assertTrue(str_contains(implode("\n", Diff::compute($spec, $portal)['notes']), 'поля P_PAY/PROJECT ещё нет на портале'), 'поле');
});

test('План: required_from — операция по полю, совпадает — нет, без права ядра — ошибка', function () {
    $yaml = str_replace('APPROVED: {label: Согласовано, type: boolean}',
        'APPROVED: {label: Согласовано, type: boolean, required_from: PAID}', file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    $spec = specFromYaml($yaml);
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops'], 'совпадает');
    unset($portal['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['required_from']);
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['field.required_from:TEST_REQUESTS:APPROVED'], opNames($ops));
    assertSame('PAID', $ops[0]['stage']);
    $back = portalFromSpec(sampleSpec());
    $back['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['required_from'] = 'PAID';
    $ops = Diff::compute(sampleSpec(), $back)['ops'];
    assertSame(['field.required_from:TEST_REQUESTS:APPROVED'], opNames($ops), 'снять');
    assertSame(null, $ops[0]['stage']);
    $portal['meta'] = ['attribute_config' => false];
    assertTrue(str_contains(implode("\n", Diff::compute($spec, $portal)['errors']), 'лицензи'), 'нет права ядра');
});

test('План: visible_to — операция полным списком, без права ядра и с неизвестной группой — ошибка', function () {
    $yaml = str_replace('APPROVED: {label: Согласовано, type: boolean}',
        'APPROVED: {label: Согласовано, type: boolean, visible_to: [group:TEST_APPROVERS]}', file_get_contents(__DIR__ . '/fixtures/sample.yaml'));
    $spec = specFromYaml($yaml);
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops'], 'совпадает');
    unset($portal['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['visible_to']);
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['field.visibility:TEST_REQUESTS:APPROVED'], opNames($ops));
    assertSame(['group:TEST_APPROVERS'], $ops[0]['groups']);
    $back = portalFromSpec(sampleSpec());
    $back['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']['visible_to'] = ['group:TEST_APPROVERS'];
    $ops = Diff::compute(sampleSpec(), $back)['ops'];
    assertSame([[]], array_column($ops, 'groups'), 'снять — видят все');
    $portal['meta'] = ['field_visibility' => false];
    assertTrue(str_contains(implode("\n", Diff::compute($spec, $portal)['errors']), 'лицензи'), 'нет права ядра');
    $unknown = specFromYaml(str_replace('group:TEST_APPROVERS]}', 'group:NO_SUCH]}', $yaml));
    assertTrue(str_contains(implode("\n", Diff::compute($unknown, portalFromSpec($unknown))['errors']), 'NO_SUCH'), 'неизвестная группа');
});

test('План: смена цвета стадии видна в строке плана', function () {
    $spec = sampleSpec();
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['TEST_REQUESTS']['stages'][2]['color'] = '#FF0000';
    $diff = Diff::compute($spec, $portal);
    $line = Diff::describe($diff['ops'][0]);
    assertTrue(str_contains($line, 'цвет #FF0000 → #00AA00'), $line);
});
