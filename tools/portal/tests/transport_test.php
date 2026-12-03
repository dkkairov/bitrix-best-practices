<?php
/** Транспорт: сборка потока для сервера, разбор ответа, выбор портала — без портала. */

declare(strict_types=1);

test('Транспорт: вход, словарь, общая часть и скрипт — один PHP-поток', function () {
    foreach (['state', 'apply', 'items'] as $script) {
        $code = Transport::compose($script, ['ops' => [], 'root' => '/opt/www']);
        assertTrue(str_starts_with($code, '<?php'), 'начинается с <?php');
        assertSame(1, substr_count($code, '<?php'), 'открывающий тег один');
        assertTrue(!str_contains($code, 'declare(strict_types'), 'declare в потоке нет');
        assertTrue(str_contains($code, "\$GLOBALS['PORTAL_INPUT']"), 'вход передан');
        assertTrue(str_contains($code, 'final class PortalModel'), 'словарь модели подключён');
        assertTrue(str_contains($code, 'function portal_out('), 'общая часть подключена');
    }
});

test('Транспорт: собранные скрипты — синтаксически верный PHP этой версии', function () {
    foreach (['state', 'apply', 'items'] as $script) {
        $file = tempnam(sys_get_temp_dir(), 'portal') . '.php';
        file_put_contents($file, Transport::compose($script, ['root' => '/opt/www']));
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        @unlink($file);
        assertSame(0, $code, "{$script}: " . implode(' ', $out));
    }
});

test('Транспорт: ответ — JSON между маркерами, шум ядра вокруг не мешает', function () {
    $out = "Notice: что-то\n" . Transport::MARK_BEGIN . '{"a":1}' . Transport::MARK_END . "\nещё вывод";
    assertSame(['a' => 1], Transport::extract($out));
    assertSame(null, Transport::extract('PHP Fatal error: …'));
    assertSame(null, Transport::extract(Transport::MARK_BEGIN . '{"a":'));
    // маркеры в общей части совпадают с классом
    $bootstrap = (string) file_get_contents(dirname(__DIR__) . '/remote/_bootstrap.php');
    assertTrue(str_contains($bootstrap, Transport::MARK_BEGIN) && str_contains($bootstrap, Transport::MARK_END), 'маркеры совпадают');
});

test('Транспорт: портал задаётся явно — без --transport ошибка, даже если в .env есть доступ к серверу', function () {
    assertThrows(fn () => Transport::fromOptions([], ['SSH_HOST' => 'portal.example', 'SSH_USER' => 'bitrix']),
        '--transport=docker', 'без транспорта');
});

test('Транспорт: docker — стенд по умолчанию, под bitrix', function () {
    $t = Transport::fromOptions(['transport' => 'docker'], []);
    assertSame(['docker', 'compose', 'exec', '-T', '--user=bitrix', 'php', 'php'], $t->command());
    assertSame('/opt/www', $t->root());
    assertTrue(str_contains($t->describe(), 'C:/docker/b24-test'), 'папка стенда в описании');
});

test('Транспорт: ssh — из .env, ключи важнее; root запрещён', function () {
    $env = ['SSH_HOST' => 'portal.example', 'SSH_USER' => 'bitrix', 'SSH_PORT' => '2222', 'PORTAL_ROOT' => '/home/bitrix/www'];
    $t = Transport::fromOptions(['transport' => 'ssh'], $env);
    assertSame(['ssh', '-p', '2222', '-o', 'BatchMode=yes', 'bitrix@portal.example', 'php'], $t->command());
    assertSame('/srv/www', Transport::fromOptions(['transport' => 'ssh', 'root' => '/srv/www'], $env)->root());
    assertThrows(fn () => Transport::fromOptions(['transport' => 'ssh'], ['SSH_USER' => 'root'] + $env), 'не запускается от root', 'root');
    $sudo = Transport::fromOptions(['transport' => 'ssh'], ['SSH_USER' => 'deploy', 'SSH_SUDO_USER' => 'bitrix'] + $env);
    assertSame('sudo -n -u bitrix php', $sudo->command()[6]);
    assertThrows(fn () => Transport::fromOptions(['transport' => 'ssh'], ['SSH_SUDO_USER' => 'root'] + $env), 'не запускается от root', 'sudo root');
    assertThrows(fn () => Transport::fromOptions(['transport' => 'ssh'], ['SSH_HOST' => 'a; rm -rf /'] + $env), 'только латиница', 'инъекция');
    assertThrows(fn () => Transport::fromOptions(['transport' => 'ssh'], ['SSH_HOST' => 'h', 'SSH_USER' => 'bitrix']), 'PORTAL_ROOT', 'нет корня');
});

test('Транспорт: ssh — файл ключа SSH_KEY только этим ключом; нет файла — ошибка', function () {
    $env = ['SSH_HOST' => 'portal.example', 'SSH_USER' => 'bitrix', 'PORTAL_ROOT' => '/home/bitrix/www', 'SSH_KEY' => __FILE__];
    assertSame(['ssh', '-p', '22', '-o', 'BatchMode=yes', '-i', __FILE__, '-o', 'IdentitiesOnly=yes', 'bitrix@portal.example', 'php'],
        Transport::fromOptions(['transport' => 'ssh'], $env)->command());
    assertThrows(fn () => Transport::fromOptions(['transport' => 'ssh'], ['SSH_KEY' => __DIR__ . '/no-such-key'] + $env),
        'нет файла ключа', 'нет файла');
});

test('Транспорт: .env — комментарии, кавычки, пустой файл', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "# доступ\nSSH_HOST=portal.example\nSSH_USER=\"bitrix\"\n\nPORTAL_ROOT='/home/bitrix/www'\nbad line\n");
    $env = Transport::readEnv($file);
    @unlink($file);
    assertSame(['SSH_HOST' => 'portal.example', 'SSH_USER' => 'bitrix', 'PORTAL_ROOT' => '/home/bitrix/www'], $env);
    assertSame([], Transport::readEnv(null));
});
