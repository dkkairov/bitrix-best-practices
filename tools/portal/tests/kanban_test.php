<?php
/** Поля карточки канбана (общая настройка «для всех»): kanban у смарт-процесса. */

declare(strict_types=1);

function kanbanSpecYaml(string $kanban): string
{
    return <<<YAML
smart_processes:
  P_PROJ: {title: Проекты, features: {stages: false}}
  P_PAY:
    title: Платежи
    features: {stages: false}
    parents:
      P_PROJ: {children_tab: false}
    fields:
      NOTE: {label: Примечание, type: string}
    kanban: {$kanban}
YAML;
}

test('Канбан: kanban — поля карточки по порядку; PARENT_ID_ — только объявленного родителя', function () {
    $spec = specFromYaml(kanbanSpecYaml('[TITLE, OPPORTUNITY, PARENT_ID_P_PROJ, NOTE, LAST_ACTIVITY_BY_TIME]'));
    assertSame(['TITLE', 'OPPORTUNITY', 'PARENT_ID_P_PROJ', 'NOTE', 'LAST_ACTIVITY_BY_TIME'], $spec['smart_processes']['P_PAY']['kanban']);
    assertSame(null, $spec['smart_processes']['P_PROJ']['kanban'], 'не задано — канбан не ведётся');
    assertThrows(fn () => specFromYaml(kanbanSpecYaml('[TITLE, PARENT_ID_P_NONE]')), 'PARENT_ID_P_NONE — P_NONE не родитель P_PAY', 'родитель');
    assertThrows(fn () => specFromYaml(kanbanSpecYaml('[TITLE, TITLE]')), 'kanban: поле TITLE повторяется', 'повтор');
    assertThrows(fn () => specFromYaml(kanbanSpecYaml('[]')), 'kanban: ожидается непустой список полей', 'пусто');
});

test('План: канбан отличается порядком или составом — kanban.set; совпал — изменений нет', function () {
    $spec = specFromYaml(kanbanSpecYaml('[TITLE, OPPORTUNITY, PARENT_ID_P_PROJ]'));
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['smart_processes']['P_PAY']['kanban'] = ['TITLE', 'PARENT_ID_P_PROJ', 'OPPORTUNITY'];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['kanban.set:P_PAY:'], opNames($ops));
    assertSame(['TITLE', 'OPPORTUNITY', 'PARENT_ID_P_PROJ'], $ops[0]['fields']);
    assertSame('~ P_PAY: карточка канбана — TITLE, OPPORTUNITY, PARENT_ID_P_PROJ (было TITLE, PARENT_ID_P_PROJ, OPPORTUNITY)',
        Diff::describe($ops[0]));
    $portal['smart_processes']['P_PAY']['kanban'] = null;
    assertTrue(str_contains(Diff::describe(Diff::compute($spec, $portal)['ops'][0]), '(было по умолчанию)'), 'общей настройки не было');
});

test('План: у сотрудников личные настройки канбана — kanban.set их сбрасывает, даже если общая совпала', function () {
    $spec = specFromYaml(kanbanSpecYaml('[TITLE, OPPORTUNITY]'));
    $portal = portalFromSpec($spec);
    $portal['smart_processes']['P_PAY']['kanban_personal'] = 3;
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['kanban.set:P_PAY:'], opNames($ops));
    assertTrue(str_contains(Diff::describe($ops[0]), 'личные настройки канбана у 3 сотрудников сбрасываются'), Diff::describe($ops[0]));
});
