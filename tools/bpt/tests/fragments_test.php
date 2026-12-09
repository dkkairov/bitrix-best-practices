<?php
/** Тесты фрагментов: раскрытие use/with до сборки (src/Fragments.php, SPEC.md «Фрагменты»). */

declare(strict_types=1);

/** Спецификация с локальными фрагментами. */
function fragmentSpec(array $fragments, array $steps): array
{
    return ['bizproc' => 1, 'name' => 'Тест', 'fragments' => $fragments, 'steps' => $steps];
}

/** Фрагмент «напомнить»: строка, подстановка в ключ, список, необязательный параметр. */
function reminderFragment(): array
{
    return ['reminder' => [
        'params' => [
            'users' => 'кому',
            'role'  => 'роль в тексте',
            'done'  => 'переменная «ответ получен»',
            'text'  => ['default' => 'Напоминание (${role})'],
            'id'    => ['default' => null],
        ],
        'body' => [
            ['notify' => ['id' => '${id}', 'title' => 'Напомнить: ${role}', 'MessageType' => '4',
                'MessageUserFrom' => ['{=Document:ASSIGNED_BY_ID}'],
                'MessageUserTo' => ['${users}', '{=Document:ASSIGNED_BY_ID}'],
                'MessageSite' => '${text}']],
            ['set_var' => ['title' => 'Ответ получен', 'VariableValue' => ['${done}' => 'Y']]],
        ],
    ]];
}

test('Фрагменты: вызов раскрывается в те же шаги, что написаны копией — шаблон байт в байт', function () {
    $expanded = Fragments::expand(fragmentSpec(reminderFragment(), [
        ['use' => 'reminder', 'with' => ['users' => '{=Variable:pm}', 'role' => 'руководитель', 'done' => 'pm_done']],
    ]));
    $copy = [
        ['notify' => ['title' => 'Напомнить: руководитель', 'MessageType' => '4',
            'MessageUserFrom' => ['{=Document:ASSIGNED_BY_ID}'],
            'MessageUserTo' => ['{=Variable:pm}', '{=Document:ASSIGNED_BY_ID}'],
            'MessageSite' => 'Напоминание (руководитель)']],
        ['set_var' => ['title' => 'Ответ получен', 'VariableValue' => ['pm_done' => 'Y']]],
    ];
    assertSame($copy, $expanded['steps'], 'умолчание ссылается на параметр; id: ~ — ключ выпадает');
    assertTrue(!array_key_exists('fragments', $expanded), 'библиотека из спецификации убрана');

    $variables = ['pm_done' => ['Name' => 'Ответ', 'Type' => 'string'], 'pm' => ['Name' => 'Руководитель', 'Type' => 'user']];
    $a = (new Compiler(Catalog::load()))->compile(['variables' => $variables] + fragmentSpec(reminderFragment(), [
        ['use' => 'reminder', 'with' => ['users' => '{=Variable:pm}', 'role' => 'руководитель', 'done' => 'pm_done']],
    ]));
    $b = (new Compiler(Catalog::load()))->compile(['bizproc' => 1, 'name' => 'Тест', 'variables' => $variables, 'steps' => $copy]);
    assertSame([], $a['errors']);
    assertSame(BptFile::toJson($b['bpt']), BptFile::toJson($a['bpt']), 'собранный шаблон совпадает');
});

test('Фрагменты: список-параметр разворачивается в список, вложенный вызов, ветки', function () {
    $fragments = [
        'stop' => ['params' => ['why' => 'причина'], 'body' => [['terminate' => ['title' => 'Стоп: ${why}']]]],
        'check' => [
            'params' => ['var' => 'переменная', 'extra' => ['default' => []], 'then' => 'шаги'],
            'body' => [['if' => ['title' => 'Проверка ${var}', 'branches' => [
                ['title' => 'Пусто', 'when' => ['propertyvariablecondition' => [['${var}', 'empty', '', '0']]],
                    'steps' => ['${then}', ['use' => 'stop', 'with' => ['why' => '${var} пуста']]]],
                '${extra}',
                ['title' => 'Иначе', 'else' => true, 'steps' => []],
            ]]]],
        ],
    ];
    $steps = Fragments::expand(fragmentSpec($fragments, [
        ['use' => 'check', 'with' => ['var' => 'pm', 'then' => [['set_var' => ['VariableValue' => ['pm' => '1']]]]]],
    ]))['steps'];
    $branches = $steps[0]['if']['branches'];
    assertSame(2, count($branches), 'пустой список extra — ветки нет');
    assertSame([['set_var' => ['VariableValue' => ['pm' => '1']]], ['terminate' => ['title' => 'Стоп: pm пуста']]],
        $branches[0]['steps'], 'слот then развёрнут, вложенный фрагмент раскрыт');
    assertSame([['pm', 'empty', '', '0']], $branches[0]['when']['propertyvariablecondition']);
});

test('Фрагменты: библиотека из файла — путь от папки спецификации', function () {
    $lib = tmpPath('.fragments.yaml');
    file_put_contents($lib, "bizproc_fragments: 1\nx-text: &t Готово\nfragments:\n  done:\n    params: {to: стадия}\n"
        . "    body:\n      - change_stage: {title: *t, TargetStatus: \"\${to}\"}\n");
    $spec = ['bizproc' => 1, 'name' => 'Тест', 'imports' => [basename($lib)],
        'steps' => [['use' => 'done', 'with' => ['to' => 'DT1000_10:CLIENT']]]];
    $steps = Fragments::expand($spec, dirname($lib))['steps'];
    assertSame([['change_stage' => ['title' => 'Готово', 'TargetStatus' => 'DT1000_10:CLIENT']]], $steps);
    $r = (new Compiler(Catalog::load()))->compile($spec, dirname($lib));
    assertSame([], $r['errors']);
    assertSame('DT1000_10:CLIENT', $r['bpt']['TEMPLATE'][0]['Children'][0]['Properties']['TargetStatus']);
    assertThrows(fn () => Fragments::expand($spec), 'папка спецификации неизвестна', 'относительный путь без папки');
    assertThrows(fn () => Fragments::expand(['imports' => ['нет.yaml']] + $spec, dirname($lib)), 'нет файла', 'нет файла');
});

test('Фрагменты: ошибки — неизвестный фрагмент, параметр, нет обязательного, рекурсия', function () {
    $call = fn (array $with, string $name = 'reminder') => Fragments::expand(fragmentSpec(reminderFragment(),
        [['use' => $name, 'with' => $with]]));
    $ok = ['users' => 'u', 'role' => 'r', 'done' => 'd'];
    assertThrows(fn () => $call($ok, 'remindr'), 'неизвестный фрагмент «remindr»; известные: reminder', 'опечатка в имени');
    assertThrows(fn () => $call($ok + ['user' => 'x']), 'неизвестные параметры user', 'опечатка в параметре');
    assertThrows(fn () => $call(['users' => 'u', 'role' => 'r']), 'не передан обязательный параметр «done»', 'нет обязательного');
    assertThrows(fn () => $call(['users' => 'u', 'role' => ['a'], 'done' => 'd']), 'подставляется в строку',
        'список внутри строки');
    assertThrows(fn () => Fragments::expand(fragmentSpec(['a' => ['body' => [['terminate' => ['title' => '${x}']]]]],
        [['use' => 'a']])), 'ссылка на ${x}', 'параметр не объявлен');
    assertThrows(fn () => Fragments::expand(fragmentSpec(['a' => ['body' => [['use' => 'b']]], 'b' => ['body' => [['use' => 'a']]]],
        [['use' => 'a']])), 'вызывает сам себя: a → b → a', 'рекурсия');
    assertThrows(fn () => Fragments::expand(['steps' => [['use' => 'a']]]), 'нет ни одного', 'вызов без библиотеки');
    assertThrows(fn () => Fragments::expand(fragmentSpec(reminderFragment(), [['use' => 'reminder', 'with' => $ok, 'title' => 'x']])),
        'только ключи use и with', 'лишний ключ у вызова');
    assertThrows(fn () => Fragments::expand(fragmentSpec(['a' => ['steps' => []]], [])), 'неизвестные ключи steps',
        'тело фрагмента — body');

    $r = (new Compiler(Catalog::load()))->compile(fragmentSpec(reminderFragment(), [['use' => 'remindr']]));
    assertTrue((bool) array_filter($r['errors'], fn ($e) => str_contains($e, 'неизвестный фрагмент')),
        'сборщик выдаёт ошибку, файл не пишется');
});

test('Фрагменты: подставленное значение не пересматривается', function () {
    $steps = Fragments::expand(fragmentSpec(reminderFragment(),
        [['use' => 'reminder', 'with' => ['users' => 'u', 'role' => '${done}', 'done' => 'd']]]))['steps'];
    assertSame('Напомнить: ${done}', $steps[0]['notify']['title']);
});
