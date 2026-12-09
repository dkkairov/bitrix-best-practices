<?php
/** Шаблоны БП и роботы в спецификации портала (src/Bizproc.php): проверка, снимок, план, выгрузка. */

declare(strict_types=1);

/** Спецификация с шаблоном и роботами (синтетика): заявки, проекты с руководителем, группа согласующих. */
function bizprocSpecYaml(string $bizproc = ''): string
{
    return <<<YAML
groups:
  TEST_APPROVERS: {name: Согласующие}
smart_processes:
  TEST_PROJECTS:
    title: Проекты
    features: {stages: false, use_in_userfield: true}
    fields:
      MANAGER: {label: Руководитель, type: employee}
  TEST_REQUESTS:
    title: Заявки
    features: {bizproc: true, automation: true}
    stages:
      - {code: NEW, name: Новые}
      - {code: APPROVAL, name: Согласование}
      - {code: PAID, name: Оплачено}
      - {code: SUCCESS, name: Успех, semantics: success}
      - {code: FAIL, name: Провал, semantics: fail}
    fields:
      PROJECT: {label: Проект, type: crm, link: [TEST_PROJECTS]}
      APPROVED: {label: Согласовано, type: boolean}
YAML . "\n" . ($bizproc !== '' ? $bizproc : <<<'YAML'
bizproc:
  templates:
    TEST_APPROVAL:
      process: TEST_REQUESTS
      name: Согласование заявки
      spec:
        steps:
          - get_smart_item:
              id: project
              DynamicTypeId: "{{smart:TEST_PROJECTS}}"
              ReturnFields: ["{{field:TEST_PROJECTS/MANAGER}}"]
              DynamicFilterFields:
                items: [[{object: Document, field: ID, operator: "=", value: "{=Document:{{field:PROJECT}}}"}, AND]]
          - approve:
              id: task
              Users: ["{=@project:{{field:TEST_PROJECTS/MANAGER}}}", "{{group:TEST_APPROVERS}}"]
              Name: Согласуйте
              ApproveType: any
              TimeoutDuration: "1"
              TimeoutDurationType: d
              on_yes:
                - set_field: {FieldValue: {"{{field:APPROVED}}": "Y"}}
                - change_stage: {TargetStatus: "{{stage:PAID}}"}
              on_no:
                - change_stage: {TargetStatus: "{{stage:NEW}}"}
  robots:
    TEST_REQUESTS:
      APPROVAL:
        - start_workflow: {DocumentId: "{=Document:ID}", TemplateId: "{{template:TEST_APPROVAL}}"}
      PAID:
        - change_stage: {TargetStatus: "{{stage:SUCCESS}}", delay: {value: 3, unit: d}}
YAML);
}

/** Портал после apply: ID типов и групп, шаблоны и роботы — ровно то, что собрал бы CLI. */
function bizprocPortal(array $spec, bool $withBizproc = true): array
{
    $state = portalFromSpec($spec);
    $n = 0;
    foreach ($state['smart_processes'] as $code => &$type) {
        $n++;
        $type['ids'] = ['entity_type_id' => 1030 + $n, 'type_id' => 3 + $n, 'stage_prefix' => 'DT' . (1030 + $n) . '_7:'];
    }
    unset($type);
    foreach ($state['groups'] as $code => &$group) {
        $group['id'] = 21;
    }
    unset($group);
    $state['bizproc'] = ['templates' => [], 'robots' => [], 'document_fields' => [], 'template_ids' => [], 'errors' => []];
    foreach (array_keys($spec['bizproc']['templates']) as $code) {
        $state['bizproc']['templates'][$code] = null;
    }
    if (!$withBizproc) {
        return $state;
    }
    $id = 40;
    foreach ($spec['bizproc']['templates'] as $code => $tpl) {
        $state['bizproc']['template_ids'][$code] = ++$id;
    }
    foreach ($spec['bizproc']['templates'] as $code => $tpl) {
        $bpt = Bizproc::compileTemplate($tpl, Bizproc::snapshot($spec, $state, $tpl['process']))['bpt'];
        $state['bizproc']['templates'][$code] = ['id' => $state['bizproc']['template_ids'][$code], 'process' => $tpl['process'],
            'found_by' => 'code', 'name' => $tpl['name'], 'description' => $tpl['description'],
            'auto_execute' => Bizproc::AUTOSTART[$tpl['autostart']], 'active' => $tpl['active'],
            'template' => $bpt['TEMPLATE'], 'parameters' => $bpt['PARAMETERS'], 'variables' => $bpt['VARIABLES'], 'constants' => $bpt['CONSTANTS']];
    }
    foreach ($spec['bizproc']['robots'] as $process => $stages) {
        foreach ($stages as $stage => $steps) {
            $robots = Bizproc::compileRobots($steps, Bizproc::snapshot($spec, $state, $process))['robots'];
            // так их отдаёт Robot::toArray(): задержка с подписью, свойства — числами там, где ядро их так хранит
            foreach ($robots as &$robot) {
                if (isset($robot['Delay'])) {
                    $robot['DelayName'] = 'A1_2_3_4';
                    $robot['Delay']['value'] = (int) $robot['Delay']['value'];
                }
            }
            unset($robot);
            // условие ядро отдаёт строками mixedcondition ветки шаблона (remote: portal_robots)
            foreach ($robots as &$robot) {
                if (isset($robot['Condition'])) {
                    $robot['Condition'] = Bizproc::canonCondition($robot['Condition']);
                }
            }
            unset($robot);
            $state['bizproc']['robots'][$process][$stage] = $robots;
        }
    }
    return $state;
}

test('bizproc: спецификация — процесс, стадия, задержка и ветки робота проверяются', function () {
    $bad = <<<'YAML'
bizproc:
  templates:
    lower: {process: TEST_REQUESTS, name: X, spec: {steps: []}}
    TEST_NO_PROCESS: {process: NOPE, name: X, spec: {steps: []}}
    TEST_NO_STEPS: {process: TEST_REQUESTS, name: X, autostart: always}
  robots:
    TEST_REQUESTS:
      NOPE: []
      PAID:
        - change_stage: {TargetStatus: x, delay: {value: 0, unit: w}}
        - approve: {Users: [x], Name: x, on_yes: []}
YAML;
    assertThrows(fn () => specFromYaml(bizprocSpecYaml($bad)), 'bizproc.templates.lower', 'код шаблона');
    try {
        specFromYaml(bizprocSpecYaml($bad));
    } catch (PortalException $e) {
        $text = implode("\n", $e->details);
        foreach (['TEST_NO_PROCESS.process', 'TEST_NO_STEPS.autostart', 'TEST_NO_STEPS: нужен file', 'robots.TEST_REQUESTS.NOPE: стадии NOPE нет',
            'PAID[0].delay', 'PAID[1]: у робота не бывает «on_yes»'] as $needle) {
            assertTrue(str_contains($text, $needle), "ошибка «{$needle}» в:\n{$text}");
        }
    }
});

test('bizproc: check без портала — собирается по условным ID, неизвестный плейсхолдер — ошибка', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $result = Bizproc::checkOffline($spec);
    assertSame([], $result['errors']);
    $broken = str_replace('{{field:APPROVED}}', '{{field:NO_SUCH}}', bizprocSpecYaml());
    $errors = Bizproc::checkOffline(specFromYaml($broken))['errors'];
    assertTrue(str_contains(implode("\n", $errors), 'нет field «NO_SUCH»'), 'неизвестное поле: ' . implode("\n", $errors));
});

test('bizproc: снимок по живому порталу — коды спецификации → ID портала', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $snap = Bizproc::snapshot($spec, bizprocPortal($spec, false), 'TEST_REQUESTS');
    assertSame('UF_CRM_5_APPROVED', $snap->resolve('field', 'APPROVED'));
    assertSame('UF_CRM_4_MANAGER', $snap->resolve('field', 'TEST_PROJECTS/MANAGER'));
    assertSame('DT1032_7:PAID', $snap->resolve('stage', 'PAID'));
    assertSame('group_g21', $snap->resolve('group', 'TEST_APPROVERS'));
    assertSame('1031', $snap->resolve('smart', 'TEST_PROJECTS'));
    // шаблона ещё нет — метка, ID подставит apply по SYSTEM_CODE
    assertSame('@@PORTAL-TEMPLATE:TEST_APPROVAL@@', $snap->resolve('template', 'TEST_APPROVAL'));
});

test('bizproc: план — создать шаблон и роботов; после apply — изменений нет', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $diff = Bizproc::diff($spec, bizprocPortal($spec, false), false);
    assertSame([], $diff['errors']);
    assertSame(['template.set:TEST_REQUESTS:TEST_APPROVAL', 'robots.set:TEST_REQUESTS:', 'robots.set:TEST_REQUESTS:'], opNames($diff['ops']));
    assertSame(['create'], $diff['ops'][0]['changes']);
    assertTrue(str_contains(json_encode($diff['ops'][1]['robots']), '@@PORTAL-TEMPLATE:TEST_APPROVAL@@'), 'робот ссылается на метку шаблона');
    assertSame(['type' => 'after', 'value' => 3, 'valueType' => 'd'], array_slice($diff['ops'][2]['robots'][0]['Delay'], 0, 3));
    $bpt = unserialize(gzuncompress(base64_decode($diff['ops'][0]['bpt'])), ['allowed_classes' => false]);
    assertSame([], $bpt['DOCUMENT_FIELDS'], 'поля документа в шаблон не кладутся');

    $after = Bizproc::diff($spec, bizprocPortal($spec), false);
    assertSame([], $after['ops']);
    assertSame([], $after['errors']);
});

test('bizproc: план — правка в дизайнере, имя, найден по имени, роботы — изменения', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $portal = bizprocPortal($spec);
    $portal['bizproc']['templates']['TEST_APPROVAL']['template'][0]['Children'][1]['Properties']['Name'] = 'Поправили руками';
    $portal['bizproc']['templates']['TEST_APPROVAL']['name'] = 'Старое имя';
    $portal['bizproc']['templates']['TEST_APPROVAL']['found_by'] = 'name';
    $portal['bizproc']['robots']['TEST_REQUESTS']['PAID'][0]['Delay']['value'] = 5;
    $ops = Bizproc::diff($spec, $portal, false)['ops'];
    assertSame(['system_code', 'name', 'content'], $ops[0]['changes']);
    assertSame(['id' => 41, 'name' => 'Старое имя'], $ops[0]['was']);
    assertSame('robots.set', $ops[1]['op']);
    assertSame('PAID', $ops[1]['stage']);
    assertTrue(str_contains(Bizproc::describe($ops[0]), 'резервную копию'), 'план говорит о резервной копии');
});

test('bizproc: не собирается по порталу при других изменениях в плане — замечание, а не ошибка', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $portal = bizprocPortal($spec, false);
    unset($portal['smart_processes']['TEST_REQUESTS']['fields']['APPROVED']);   // поле создаст этот же apply
    $deferred = Bizproc::diff($spec, $portal, true);
    assertSame([], $deferred['errors']);
    assertTrue(str_contains(implode("\n", $deferred['notes']), 'повторите plan после apply'), 'замечание про второй проход');
    assertTrue(count(Bizproc::diff($spec, $portal, false)['errors']) > 0, 'без других изменений — ошибка');
});

test('bizproc: pull → спецификация → план без изменений (поля связанного процесса — плейсхолдером)', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $portal = bizprocPortal($spec);
    $pulled = Bizproc::pull($spec, $portal, true);
    $yaml = json_encode($pulled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    assertTrue(str_contains($yaml, '{{field:TEST_PROJECTS/MANAGER}}'), 'поле проекта — плейсхолдером');
    assertTrue(!str_contains($yaml, 'UF_CRM_4_MANAGER') && !str_contains($yaml, 'DynamicEntityFields'), 'без ID связанного процесса');
    assertSame(['value' => 3, 'unit' => 'd'], $pulled['robots']['TEST_REQUESTS']['PAID'][0]['change_stage']['delay']);
    $document = Spec::toDocument($spec);
    $document['bizproc'] = Bizproc::toDocument($pulled);
    $again = Spec::normalize($document);
    assertSame([], Bizproc::diff($again, $portal, false)['ops']);
});

test('bizproc: файл шаблона подставляется относительно спецификации', function () {
    $dir = sys_get_temp_dir() . '/portal-bizproc-' . getmypid();
    @mkdir($dir . '/bp', 0777, true);
    file_put_contents("{$dir}/bp/t.yaml", "steps:\n  - change_stage: {TargetStatus: \"{{stage:PAID}}\"}\n");
    file_put_contents("{$dir}/portal.yaml", bizprocSpecYaml("bizproc:\n  templates:\n    TEST_FILE: {process: TEST_REQUESTS, name: Из файла, file: bp/t.yaml}\n"));
    $spec = Spec::normalize(Spec::load("{$dir}/portal.yaml"));
    assertSame('bp/t.yaml', $spec['bizproc']['templates']['TEST_FILE']['file']);
    assertSame('Из файла', $spec['bizproc']['templates']['TEST_FILE']['spec']['name']);
    assertSame('bp/t.yaml', Spec::toDocument($spec)['bizproc']['templates']['TEST_FILE']['file'], 'документ ссылается на файл');
    unlink("{$dir}/bp/t.yaml");
    assertThrows(fn () => Spec::load("{$dir}/portal.yaml"), 'нет файла', 'файла нет — ошибка');
    unlink("{$dir}/portal.yaml");
    rmdir("{$dir}/bp");
    rmdir($dir);
});

test('bizproc: фрагменты в файле шаблона раскрываются при загрузке, imports — от файла шаблона', function () {
    $dir = sys_get_temp_dir() . '/portal-bizproc-frag-' . getmypid();
    @mkdir($dir . '/bp', 0777, true);
    file_put_contents("{$dir}/bp/lib.yaml", 'fragments:' . "\n" . '  to_stage:' . "\n" . '    params: {stage: стадия}' . "\n"
        . '    body: [{change_stage: {title: "В ${stage}", TargetStatus: "{{stage:${stage}}}"}}]' . "\n");
    file_put_contents("{$dir}/bp/t.yaml", "imports: [lib.yaml]\nsteps:\n  - use: to_stage\n    with: {stage: PAID}\n");
    file_put_contents("{$dir}/portal.yaml", bizprocSpecYaml("bizproc:\n  templates:\n    TEST_FILE: {process: TEST_REQUESTS, name: Из файла, file: bp/t.yaml}\n"));
    $spec = Spec::normalize(Spec::load("{$dir}/portal.yaml"));
    $tpl = $spec['bizproc']['templates']['TEST_FILE']['spec'];
    assertSame([['change_stage' => ['title' => 'В PAID', 'TargetStatus' => '{{stage:PAID}}']]], $tpl['steps']);
    assertTrue(!isset($tpl['imports']) && !isset($tpl['fragments']), 'библиотеки в шаблоне не остаются');
    file_put_contents("{$dir}/bp/t.yaml", "imports: [lib.yaml]\nsteps:\n  - use: to_stag\n");
    assertThrows(fn () => Spec::load("{$dir}/portal.yaml"), 'неизвестный фрагмент', 'опечатка в имени — ошибка загрузки');
    foreach (['bp/lib.yaml', 'bp/t.yaml', 'portal.yaml'] as $file) {
        unlink("{$dir}/{$file}");
    }
    rmdir("{$dir}/bp");
    rmdir($dir);
});

test('bizproc: шаблон из дизайнера без пустого EditorComment у корня — содержимое то же', function () {
    $spec = specFromYaml(bizprocSpecYaml());
    $portal = bizprocPortal($spec);
    assertSame('', $portal['bizproc']['templates']['TEST_APPROVAL']['template'][0]['Properties']['EditorComment'] ?? null, 'сборщик пишет пустой');
    unset($portal['bizproc']['templates']['TEST_APPROVAL']['template'][0]['Properties']['EditorComment']);
    assertSame([], Bizproc::diff($spec, $portal, false)['ops']);
    $portal['bizproc']['templates']['TEST_APPROVAL']['template'][0]['Properties']['EditorComment'] = 'заметка';
    assertSame(['content'], Bizproc::diff($spec, $portal, false)['ops'][0]['changes'] ?? null, 'непустой — отличие');
});

/** Роботы с условиями поверх синтетической спецификации. */
function bizprocConditionYaml(string $paid): string
{
    return bizprocSpecYaml("bizproc:\n  templates: {}\n  robots:\n    TEST_REQUESTS:\n      PAID:\n" . $paid);
}

test('bizproc: условие робота — поля по кодам, связки «или», план пуст после apply, pull обратно', function () {
    $spec = specFromYaml(bizprocConditionYaml(<<<'YAML'
        - set_field:
            title: Отметить
            FieldValue: {"{{field:APPROVED}}": "Y"}
            condition:
              fieldcondition:
                - ["{{field:APPROVED}}", "=", "N", "0"]
                - ["{{field:PROJECT}}", "!empty", "", "1"]
                - [STAGE_ID, "=", "{{stage:PAID}}", "0"]
        - change_stage: {TargetStatus: "{{stage:SUCCESS}}", delay: {value: 3, unit: d}}
YAML));
    $portal = bizprocPortal($spec, false);
    $robots = Bizproc::compileRobots($spec['bizproc']['robots']['TEST_REQUESTS']['PAID'], Bizproc::snapshot($spec, $portal, 'TEST_REQUESTS'));
    assertSame([], $robots['errors']);
    $items = $robots['robots'][0]['Condition']['items'];
    assertSame([['object' => 'Document', 'field' => 'UF_CRM_5_APPROVED', 'operator' => '=', 'value' => 'N'], 'OR'], $items[0],
        'связка «или» второй строки — у первой (со следующей), как у ConditionGroup');
    assertSame('AND', $items[1][1]);
    assertSame('DT1032_7:PAID', $items[2][0]['value'], 'стадия — ID портала');
    assertTrue(!isset($robots['robots'][1]['Condition']), 'без условия — без Condition');

    $full = bizprocPortal($spec);
    assertSame([], Bizproc::diff($spec, $full, false)['ops'], 'после apply — изменений нет');
    $full['bizproc']['robots']['TEST_REQUESTS']['PAID'][0]['Condition'][0]['value'] = 'Y';
    assertSame(['robots.set:TEST_REQUESTS:'], opNames(Bizproc::diff($spec, $full, false)['ops']), 'правка условия на портале — изменение');
    $full = bizprocPortal($spec);
    $full['bizproc']['robots']['TEST_REQUESTS']['PAID'][0]['Condition'][0]['value'] = ['N'];
    assertSame([], Bizproc::diff($spec, $full, false)['ops'], 'значение массивом из одной строки (поле «сотрудник») — то же');

    $full = bizprocPortal($spec);
    $pulled = Bizproc::pull($spec, $full, true);
    $condition = $pulled['robots']['TEST_REQUESTS']['PAID'][0]['set_field']['condition'];
    assertSame(['{{field:APPROVED}}', '=', 'N', '0'], $condition['fieldcondition'][0], 'pull — плейсхолдер поля, fieldcondition');
    assertSame('{{stage:PAID}}', $condition['fieldcondition'][2][2]);
    $document = Spec::toDocument($spec);
    $document['bizproc'] = Bizproc::toDocument($pulled);
    assertSame([], Bizproc::diff(Spec::normalize($document), $full, false)['ops'], 'pull → спецификация → план пуст');
});

test('bizproc: условие по результату робота выше — «@id», неизвестный id — ошибка', function () {
    $yaml = <<<'YAML'
        - get_smart_item:
            id: project
            DynamicTypeId: "{{smart:TEST_PROJECTS}}"
            ReturnFields: ["{{field:TEST_PROJECTS/MANAGER}}"]
            DynamicFilterFields:
              items: [[{object: Document, field: ID, operator: "=", value: "{=Document:{{field:PROJECT}}}"}, AND]]
        - change_stage:
            TargetStatus: "{{stage:SUCCESS}}"
            condition:
              mixedcondition: [{object: "@project", field: "{{field:TEST_PROJECTS/MANAGER}}", operator: "!empty", value: "", joiner: 0}]
YAML;
    $spec = specFromYaml(bizprocConditionYaml($yaml));
    $snapshot = Bizproc::snapshot($spec, bizprocPortal($spec, false), 'TEST_REQUESTS');
    $robots = Bizproc::compileRobots($spec['bizproc']['robots']['TEST_REQUESTS']['PAID'], $snapshot);
    assertSame([], $robots['errors']);
    $row = $robots['robots'][1]['Condition']['items'][0][0];
    assertSame($robots['robots'][0]['Name'], $row['object'], 'объект — имя робота «project»');
    assertSame('UF_CRM_4_MANAGER', $row['field']);
    $full = bizprocPortal($spec);
    assertSame([], Bizproc::diff($spec, $full, false)['ops']);
    $pulled = Bizproc::pull($spec, $full, true);
    assertTrue(isset($pulled['robots']['TEST_REQUESTS']['PAID'][1]['change_stage']['condition']['mixedcondition']),
        'с результатом робота — mixedcondition');

    $bad = specFromYaml(bizprocConditionYaml(str_replace('"@project"', '"@nope"', $yaml)));
    $errors = Bizproc::compileRobots($bad['bizproc']['robots']['TEST_REQUESTS']['PAID'], $snapshot)['errors'];
    assertTrue(str_contains(implode("\n", $errors), '«@nope»'), 'неизвестный id — ошибка');
});

test('bizproc: условие робота — неверный вид и неизвестное поле — ошибки', function () {
    assertThrows(fn () => specFromYaml(bizprocConditionYaml(
        "        - change_stage: {TargetStatus: \"{{stage:SUCCESS}}\", condition: {propertyvariablecondition: [[x, \"=\", \"1\", \"0\"]]}}\n")),
        'fieldcondition', 'у робота нет переменных — только поля и результаты роботов');
    $spec = specFromYaml(bizprocConditionYaml(
        "        - change_stage: {TargetStatus: \"{{stage:SUCCESS}}\", condition: {fieldcondition: [[\"{{field:NOPE}}\", \"=\", \"1\", \"0\"]]}}\n"));
    $errors = Bizproc::checkOffline($spec)['errors'];
    assertTrue(str_contains(implode("\n", $errors), 'NOPE'), 'неизвестное поле в условии — ошибка check');
});
