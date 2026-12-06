<?php
/** Связи смарт-процессов («Связи → Привязка к элементам CRM»): parents и поле PARENT_ID_<КОД>. */

declare(strict_types=1);

function relationsSpecYaml(string $payments = ''): string
{
    return <<<YAML
smart_processes:
  P_PROJ: {title: Проекты, features: {stages: false}, fields: {PM: {label: Руководитель, type: employee}}}
  P_PAY:
    title: Платежи
    features: {stages: false}
    parents:
      P_PROJ: {children_tab: false}
    fields:
      NOTE: {label: Примечание, type: string}
    card:
      - {block: main, title: Платёж, fields: [TITLE, PARENT_ID_P_PROJ, NOTE]}
    required_system: [PARENT_ID_P_PROJ]
{$payments}
YAML;
}

/** Портал со спецификацией и ID: проекты — тип 3 (1042), платежи — тип 5 (1040). */
function relationsPortal(array $spec): array
{
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['P_PROJ']['ids'] = ['entity_type_id' => 1042, 'type_id' => 3, 'stage_prefix' => ''];
    $portal['smart_processes']['P_PAY']['ids'] = ['entity_type_id' => 1040, 'type_id' => 5, 'stage_prefix' => ''];
    return $portal;
}

test('Связи: parents и PARENT_ID_<КОД> в карточке и required_system — канонический вид', function () {
    $spec = specFromYaml(relationsSpecYaml());
    assertSame(['P_PROJ' => ['children_tab' => false]], $spec['smart_processes']['P_PAY']['parents']);
    assertSame(null, $spec['smart_processes']['P_PROJ']['parents'], 'не задано — связи не ведутся');
    assertSame(['PARENT_ID_P_PROJ'], $spec['smart_processes']['P_PAY']['required_system']);
});

test('Связи: родитель — смарт-процесс спецификации; PARENT_ID_ — только объявленного родителя', function () {
    assertThrows(fn () => specFromYaml(str_replace("      P_PROJ: {children_tab: false}", "      P_NONE: {}", relationsSpecYaml())),
        'smart_processes.P_PAY.parents.P_NONE: нет такого смарт-процесса в спецификации', 'родитель');
    assertThrows(fn () => specFromYaml(str_replace("    parents:\n      P_PROJ: {children_tab: false}\n", '', relationsSpecYaml())),
        'PARENT_ID_P_PROJ — P_PROJ не родитель P_PAY (parents)', 'поле без связи');
    assertThrows(fn () => specFromYaml(str_replace('{children_tab: false}', '{children_tab: maybe}', relationsSpecYaml())),
        'parents.P_PROJ.children_tab: ожидается true или false', 'флаг');
});

test('План: новая связь — relation.bind до карточки; после apply — изменений нет', function () {
    $spec = specFromYaml(relationsSpecYaml());
    $portal = relationsPortal($spec);
    $portal['smart_processes']['P_PAY']['parents'] = [];
    $portal['smart_processes']['P_PAY']['card'] = null;
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['relation.bind:P_PAY:P_PROJ', 'card.set:P_PAY:'], opNames($ops));
    assertSame(false, $ops[0]['children_tab']);
    assertSame('+ связь: P_PAY привязывается к P_PROJ (поле PARENT_ID_P_PROJ; вкладка в карточке P_PROJ — нет)',
        Diff::describe($ops[0]));
    $portal['smart_processes']['P_PAY']['parents'] = ['P_PROJ' => ['children_tab' => false]];
    $portal['smart_processes']['P_PAY']['card'] = $spec['smart_processes']['P_PAY']['card'];
    assertSame([], Diff::compute($spec, $portal)['ops']);
});

test('План: флаг вкладки отличается — relation.update; лишняя связь на портале — замечание, не удаление', function () {
    $spec = specFromYaml(relationsSpecYaml());
    $portal = relationsPortal($spec);
    $portal['smart_processes']['P_PAY']['parents'] = ['P_PROJ' => ['children_tab' => true], 'P_OTHER' => ['children_tab' => false]];
    $diff = Diff::compute($spec, $portal);
    assertSame(['relation.update:P_PAY:P_PROJ'], opNames($diff['ops']));
    assertTrue(str_contains(implode("\n", $diff['notes']), 'P_PAY: связь с P_OTHER не из спецификации (не снимаю)'),
        implode("\n", $diff['notes']));
});

test('Опции модулей: {{field:КОД/PARENT_ID_РОДИТЕЛЬ}} → PARENT_ID_<entityTypeId родителя>', function () {
    $yaml = relationsSpecYaml("modules:\n  d16.registry:\n    pairs: [{childScopeField: \"{{field:P_PAY/PARENT_ID_P_PROJ}}\"}]\n");
    $spec = specFromYaml($yaml);
    $portal = relationsPortal($spec);
    $portal['modules']['d16.registry']['options'] = [];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame('[{"childScopeField":"PARENT_ID_1042"}]', $ops[0]['value']);
    assertThrows(fn () => specFromYaml(str_replace('P_PAY/PARENT_ID_P_PROJ', 'P_PROJ/PARENT_ID_P_PAY', $yaml)),
        '{{field:P_PROJ/PARENT_ID_P_PAY}} — P_PAY не родитель P_PROJ', 'не родитель');
    unset($portal['smart_processes']['P_PAY']['parents']['P_PROJ']);
    assertTrue(str_contains(implode("\n", Diff::compute($spec, $portal)['notes']), 'связи P_PAY → P_PROJ ещё нет на портале'),
        'связи нет — сравнение после apply');
});
