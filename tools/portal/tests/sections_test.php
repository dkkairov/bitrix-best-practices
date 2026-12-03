<?php
/** Цифровые рабочие места: место типа в спецификации и права роли, разложенные по местам типов. */

declare(strict_types=1);

/** Синтетическая спецификация: заявки — в рабочем месте «Финансы», проекты — в CRM; роль с правами на оба. */
function sectionsYaml(string $sections = "sections:\n  finance:\n    title: Финансы\n    types: [TEST_REQUESTS]\n"): string
{
    $yaml = (string) file_get_contents(__DIR__ . '/fixtures/sample.yaml');
    $yaml = str_replace("    permissions:\n      TEST_REQUESTS:\n", "    permissions:\n      TEST_PROJECTS: {READ: all}\n      TEST_REQUESTS:\n", $yaml);
    return str_replace("crm_roles:\n", $sections . "crm_roles:\n", $yaml);
}

function indexOfOp(array $ops, string $name): int
{
    foreach (opNames($ops) as $i => $opName) {
        if (str_starts_with($opName, $name)) {
            return $i;
        }
    }
    throw new RuntimeException("нет операции {$name}: " . implode(', ', opNames($ops)));
}

test('Рабочие места: раздел sections — коды, названия, типы; без раздела — места не задаются', function () {
    $spec = specFromYaml(sectionsYaml());
    assertSame(['finance' => ['title' => 'Финансы', 'types' => ['TEST_REQUESTS']]], $spec['sections']);
    assertSame(null, sampleSpec()['sections']);
    assertSame([], specFromYaml(sectionsYaml("sections: {}\n"))['sections']);
});

test('Рабочие места: чужой тип, тип в двух местах, код не по адресу раздела — ошибки', function () {
    assertThrows(fn () => specFromYaml(sectionsYaml("sections:\n  finance: {title: Финансы, types: [NO_SUCH]}\n")),
        'нет такого смарт-процесса');
    assertThrows(fn () => specFromYaml(sectionsYaml("sections:\n  finance: {title: Ф, types: [TEST_REQUESTS]}\n"
        . "  money: {title: Д, types: [TEST_REQUESTS]}\n")), 'тип живёт в одном месте');
    assertThrows(fn () => specFromYaml(sectionsYaml("sections:\n  Finance: {title: Ф, types: []}\n")), 'sections.Finance');
});

test('Рабочие места: на пустом портале — место, перенос типа, затем роли CRM и места', function () {
    $diff = Diff::compute(specFromYaml(sectionsYaml()), emptyPortal());
    assertSame([], $diff['errors']);
    $ops = $diff['ops'];
    $create = indexOfOp($ops, 'section.create');
    $move = indexOfOp($ops, 'type.section:TEST_REQUESTS');
    $role = indexOfOp($ops, 'role.set');
    assertTrue(indexOfOp($ops, 'type.create::TEST_REQUESTS') < $create && $create < $move && $move < $role,
        'порядок: тип → место → перенос → роли: ' . implode(', ', opNames($ops)));
    $roles = array_values(array_filter($ops, fn ($op) => $op['op'] === 'role.set'));
    assertSame(2, count($roles), 'роль CRM и роль места');
    assertSame([null, ['TEST_PROJECTS']], [$roles[0]['section'] ?? null, array_keys($roles[0]['permissions'])]);
    assertSame(['finance', ['TEST_REQUESTS']], [$roles[1]['section'], array_keys($roles[1]['permissions'])]);
    assertSame('+ цифровое рабочее место finance «Финансы»', Diff::describe($ops[$create]));
    assertTrue(str_contains(Diff::describe($roles[1]), 'роль места finance TEST_TREASURER'), Diff::describe($roles[1]));
});

test('Рабочие места: портал совпадает — изменений нет', function () {
    $spec = specFromYaml(sectionsYaml());
    $diff = Diff::compute($spec, portalFromSpec($spec));
    assertSame([], $diff['ops'], implode(', ', opNames($diff['ops'])));
});

test('Рабочие места: тип перенесли вручную, мест в спецификации нет — права уходят в роль места', function () {
    $spec = specFromYaml(sectionsYaml(''));
    $portal = portalFromSpec($spec);   // права заявок — в роли CRM, как до переноса
    $portal['sections']['finansy'] = ['title' => 'Финансы', 'types' => ['TEST_REQUESTS'], 'id' => 1];
    $portal['smart_processes']['TEST_REQUESTS']['section'] = 'finansy';
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['role.set::TEST_TREASURER', 'role.set::TEST_TREASURER'], opNames($ops), 'без переноса типа обратно');
    assertSame(['TEST_PROJECTS'], array_keys($ops[0]['permissions']));
    assertSame(['finansy', true, ['TEST_REQUESTS']], [$ops[1]['section'], $ops[1]['create'], array_keys($ops[1]['permissions'])]);
});

test('Рабочие места: переименовали в интерфейсе (ядро сменило код) — узнаём по типам, код и название обратно', function () {
    $spec = specFromYaml(sectionsYaml());
    $portal = portalFromSpec($spec);
    $portal['sections'] = ['dengi' => ['title' => 'Деньги', 'types' => ['TEST_REQUESTS'], 'id' => 1]];
    $portal['smart_processes']['TEST_REQUESTS']['section'] = 'dengi';
    $portal['section_roles'] = ['dengi' => $portal['section_roles']['finance']];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['section.update::finance'], opNames($ops), 'ни переноса, ни ролей');
    assertSame('dengi', $ops[0]['find']);
    assertSame('~ цифровое рабочее место finance: код dengi → finance, «Деньги» → «Финансы»', Diff::describe($ops[0]));
});

test('Рабочие места: тип вернули в CRM — перенос, права в роль CRM, роль места пустеет', function () {
    $from = specFromYaml(sectionsYaml());
    $spec = specFromYaml(sectionsYaml("sections: {}\n"));
    $ops = Diff::compute($spec, portalFromSpec($from))['ops'];
    assertSame(['type.section:TEST_REQUESTS:', 'role.set::TEST_TREASURER', 'role.set::TEST_TREASURER'], opNames($ops));
    assertSame([null, 'finance'], [$ops[0]['section'], $ops[0]['was']]);
    assertSame(['TEST_PROJECTS', 'TEST_REQUESTS'], array_keys($ops[1]['permissions']));
    assertSame(['finance', []], [$ops[2]['section'], $ops[2]['permissions']]);
});

test('Рабочие места: pull — места и права ролей мест собираются обратно в спецификацию', function () {
    $spec = specFromYaml(sectionsYaml());
    $pulled = Spec::normalize(Spec::fromLive(portalFromSpec($spec), $spec));
    assertSame($spec['sections'], $pulled['sections']);
    assertSame($spec['crm_roles'], $pulled['crm_roles']);
    assertSame([], Diff::compute($pulled, portalFromSpec($spec))['ops']);
});

/** Роль со своим составом в рабочем месте: в «Финансах» — ещё и руководители (правка на портале вручную). */
function sectionMembersYaml(string $sectionMembers = "{finance: [group:TEST_CHIEFS, group:TEST_APPROVERS]}"): string
{
    $yaml = str_replace("groups:\n", "groups:\n  TEST_CHIEFS:\n    name: Руководство\n    description: Руководители\n", sectionsYaml());
    return str_replace("    members: [group:TEST_APPROVERS]\n",
        "    members: [group:TEST_APPROVERS]\n    section_members: {$sectionMembers}\n", $yaml);
}

test('Рабочие места: section_members — роль места со своим составом, роль CRM с общим', function () {
    $spec = specFromYaml(sectionMembersYaml());
    assertSame(['finance' => ['group:TEST_APPROVERS', 'group:TEST_CHIEFS']], $spec['crm_roles']['TEST_TREASURER']['section_members']);
    $portal = portalFromSpec($spec);
    assertSame(['group:TEST_APPROVERS'], $portal['crm_roles']['TEST_TREASURER']['members']);
    assertSame(['group:TEST_APPROVERS', 'group:TEST_CHIEFS'], $portal['section_roles']['finance']['TEST_TREASURER']['members']);
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['section_roles']['finance']['TEST_TREASURER']['members'] = ['group:TEST_APPROVERS'];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['role.set::TEST_TREASURER'], opNames($ops));
    assertSame('finance', $ops[0]['section']);
    assertSame(['group:TEST_APPROVERS', 'group:TEST_CHIEFS'], $ops[0]['members']);
    assertSame(['members'], $ops[0]['changes']);
});

test('Рабочие места: section_members — место не из sections и чужая группа — ошибки', function () {
    assertThrows(fn () => specFromYaml(sectionMembersYaml('{money: [group:TEST_CHIEFS]}')), 'section_members.money', 'место не из sections');
    assertThrows(fn () => specFromYaml(sectionMembersYaml('{finance: [TEST_CHIEFS]}')), 'section_members.finance', 'участник без group:');
    $errors = Diff::compute(specFromYaml(sectionMembersYaml('{finance: [group:NO_SUCH]}')), emptyPortal())['errors'];
    assertTrue(str_contains(implode("
", $errors), 'группы NO_SUCH'), 'чужая группа: ' . implode('; ', $errors));
});

test('Рабочие места: pull — состав роли места, отличный от роли CRM, уходит в section_members', function () {
    $spec = specFromYaml(sectionMembersYaml());
    $pulled = Spec::normalize(Spec::fromLive(portalFromSpec($spec), $spec));
    assertSame($spec['crm_roles'], $pulled['crm_roles']);
    assertSame([], Diff::compute($pulled, portalFromSpec($spec))['ops']);
    $plain = specFromYaml(sectionsYaml());
    assertTrue(!isset(Spec::fromLive(portalFromSpec($plain), $plain)['crm_roles']['TEST_TREASURER']['section_members']),
        'при одинаковом составе section_members не пишется');
});

/** Оба типа — в «Финансах»: заявки первыми, проекты вторыми. */
function orderedSectionsYaml(): string
{
    return sectionsYaml("sections:\n  finance:\n    title: Финансы\n    types: [TEST_REQUESTS, TEST_PROJECTS]\n");
}

test('Рабочие места: порядок types — порядок вкладок; расходится на портале — section.order', function () {
    $spec = specFromYaml(orderedSectionsYaml());
    assertSame(['TEST_REQUESTS', 'TEST_PROJECTS'], $spec['sections']['finance']['types']);
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['sections']['finance']['types'] = ['TEST_PROJECTS', 'TEST_REQUESTS'];
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['section.order::finance'], opNames($ops));
    assertSame(['TEST_REQUESTS', 'TEST_PROJECTS'], $ops[0]['types']);
    assertSame(['TEST_PROJECTS', 'TEST_REQUESTS'], $ops[0]['was']);
    assertTrue(str_contains(Diff::describe($ops[0]), 'порядок вкладок TEST_REQUESTS → TEST_PROJECTS'), Diff::describe($ops[0]));
});

test('Рабочие места: порядок вкладок задаётся после переноса типов в место', function () {
    $ops = Diff::compute(specFromYaml(orderedSectionsYaml()), emptyPortal())['ops'];
    assertTrue(indexOfOp($ops, 'type.section:TEST_REQUESTS') < indexOfOp($ops, 'section.order::finance'), 'после переноса');
    assertTrue(indexOfOp($ops, 'type.section:TEST_PROJECTS') < indexOfOp($ops, 'section.order::finance'), 'после переноса');
});

test('Рабочие места: pull — порядок вкладок портала остаётся порядком types', function () {
    $spec = specFromYaml(orderedSectionsYaml());
    $portal = portalFromSpec($spec);
    $portal['sections']['finance']['types'] = ['TEST_PROJECTS', 'TEST_REQUESTS'];
    assertSame(['TEST_PROJECTS', 'TEST_REQUESTS'], Spec::normalize(Spec::fromLive($portal, $spec))['sections']['finance']['types']);
});
