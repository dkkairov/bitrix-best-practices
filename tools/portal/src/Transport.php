<?php
/**
 * Доставка PHP на сервер портала: скрипт remote/<имя>.php вместе со словарём модели и входными
 * данными уходит одним потоком в stdin `php` — в контейнере стенда (docker compose exec) или на
 * сервере (ssh). Ответ — JSON между маркерами: всё, что ядро напечатает вокруг, не мешает разбору.
 *
 * Всегда под владельцем сайта, не root: от root ядро создаёт файлы кэша, которые веб-сервер потом не
 * сбросит (antipattern-cli-php-as-root). Проверка — и здесь, и в remote/_bootstrap.php.
 */

declare(strict_types=1);

final class Transport
{
    public const MARK_BEGIN = '@@PORTAL-JSON@@';
    public const MARK_END = '@@PORTAL-END@@';

    private function __construct(private readonly string $kind, private readonly array $cfg)
    {
    }

    /**
     * Ключи командной строки важнее .env. Транспорт задаётся явно (--transport или PORTAL_TRANSPORT):
     * в .env компании лежит доступ к проду, и молча уйти туда нельзя.
     */
    public static function fromOptions(array $opts, array $env): self
    {
        $kind = $opts['transport'] ?? $env['PORTAL_TRANSPORT'] ?? null;
        if ($kind === 'docker') {
            return new self('docker', [
                'dir' => $opts['docker-dir'] ?? $env['DOCKER_DIR'] ?? 'C:/docker/b24-test',
                'service' => $env['DOCKER_SERVICE'] ?? 'php',
                'user' => $env['DOCKER_USER'] ?? 'bitrix',
                'root' => $opts['root'] ?? $env['DOCKER_PORTAL_ROOT'] ?? '/opt/www',
            ]);
        }
        if ($kind === 'ssh') {
            $cfg = [
                'host' => $opts['ssh-host'] ?? $env['SSH_HOST'] ?? '',
                'user' => $opts['ssh-user'] ?? $env['SSH_USER'] ?? '',
                'port' => (string) ($opts['ssh-port'] ?? $env['SSH_PORT'] ?? '22'),
                'sudo' => $opts['sudo-user'] ?? $env['SSH_SUDO_USER'] ?? '',
                'root' => $opts['root'] ?? $env['PORTAL_ROOT'] ?? '',
                // файл ключа (без пароля: BatchMode); пусто — ключи из ~/.ssh/config и агента
                'key' => (string) ($opts['ssh-key'] ?? $env['SSH_KEY'] ?? ''),
            ];
            if ($cfg['key'] !== '' && !is_file($cfg['key'])) {
                throw new PortalException("нет файла ключа SSH_KEY: {$cfg['key']}");
            }
            foreach (['host' => 'SSH_HOST', 'user' => 'SSH_USER', 'root' => 'PORTAL_ROOT'] as $key => $name) {
                if ($cfg[$key] === '') {
                    throw new PortalException("для ssh нужен {$name} (в .env или ключом командной строки)");
                }
            }
            if ($cfg['sudo'] === 'root' || ($cfg['user'] === 'root' && $cfg['sudo'] === '')) {
                throw new PortalException('PHP портала не запускается от root: кэш ядра станет чужим веб-серверу.'
                    . ' Войдите пользователем сайта (SSH_USER=bitrix) или задайте SSH_SUDO_USER=bitrix');
            }
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $cfg['host'] . $cfg['user'] . $cfg['port'] . $cfg['sudo'])) {
                throw new PortalException('в SSH_HOST, SSH_USER, SSH_PORT, SSH_SUDO_USER — только латиница, цифры, точка, дефис');
            }
            return new self('ssh', $cfg);
        }
        throw new PortalException('укажите портал: --transport=docker (стенд) или --transport=ssh (сервер, доступ из .env);'
            . ' можно PORTAL_TRANSPORT в .env');
    }

    public function describe(): string
    {
        return $this->kind === 'docker'
            ? "docker compose ({$this->cfg['dir']}, служба {$this->cfg['service']}, пользователь {$this->cfg['user']}), {$this->cfg['root']}"
            : "ssh {$this->cfg['user']}@{$this->cfg['host']}:{$this->cfg['port']}"
                . ($this->cfg['sudo'] !== '' ? ", sudo -u {$this->cfg['sudo']}" : '') . ", {$this->cfg['root']}";
    }

    /** @return string[] */
    public function command(): array
    {
        if ($this->kind === 'docker') {
            return ['docker', 'compose', 'exec', '-T', '--user=' . $this->cfg['user'], $this->cfg['service'], 'php'];
        }
        $remote = $this->cfg['sudo'] !== '' ? "sudo -n -u {$this->cfg['sudo']} php" : 'php';
        $key = ($this->cfg['key'] ?? '') !== '' ? ['-i', $this->cfg['key'], '-o', 'IdentitiesOnly=yes'] : [];
        return ['ssh', '-p', $this->cfg['port'], '-o', 'BatchMode=yes', ...$key, "{$this->cfg['user']}@{$this->cfg['host']}", $remote];
    }

    public function root(): string
    {
        return $this->cfg['root'];
    }

    /** Один поток PHP: вход, словарь модели, общая часть, скрипт. Без declare и второго <?php. */
    public static function compose(string $script, array $input): string
    {
        $base = dirname(__DIR__);
        $parts = [];
        foreach (["{$base}/src/Model.php", "{$base}/remote/_bootstrap.php", "{$base}/remote/{$script}.php"] as $file) {
            if (!is_file($file)) {
                throw new PortalException("нет скрипта: {$file}");
            }
            $code = preg_replace('/^<\?php\s*/', '', (string) file_get_contents($file));
            $parts[] = preg_replace('/^declare\(strict_types=1\);\s*$/m', '', (string) $code);
        }
        $payload = base64_encode(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return "<?php\n\$GLOBALS['PORTAL_INPUT'] = json_decode(base64_decode('{$payload}'), true);\n" . implode("\n", $parts);
    }

    /** JSON между маркерами; null — маркеров нет (скрипт упал до вывода). */
    public static function extract(string $out): ?array
    {
        $begin = strrpos($out, self::MARK_BEGIN);
        if ($begin === false) {
            return null;
        }
        $begin += strlen(self::MARK_BEGIN);
        $end = strpos($out, self::MARK_END, $begin);
        if ($end === false) {
            return null;
        }
        $json = json_decode(substr($out, $begin, $end - $begin), true);
        return is_array($json) ? $json : null;
    }

    public function run(string $script, array $input = []): array
    {
        $input['root'] = $this->cfg['root'];
        $errFile = tempnam(sys_get_temp_dir(), 'portal');
        if ($errFile === false) {
            throw new PortalException('не удалось создать временный файл для stderr');
        }
        try {
            // stderr — в файл, а не во второй pipe: два pipe, читаемые по очереди, — ловушка proc_open
            $cwd = $this->kind === 'docker' ? $this->cfg['dir'] : null;
            $proc = proc_open($this->command(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, $cwd);
            if (!is_resource($proc)) {
                throw new PortalException('не удалось запустить: ' . implode(' ', $this->command()));
            }
            fwrite($pipes[0], self::compose($script, $input));
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($proc);
            $json = self::extract($out);
            if ($json === null) {
                $err = trim((string) file_get_contents($errFile) . ' ' . $out);
                throw new PortalException("портал, {$script}: код {$code}, ответа нет; " . mb_substr($err, 0, 2000));
            }
            if (isset($json['error'])) {
                throw new PortalException("портал, {$script}: {$json['error']}");
            }
            return $json;
        } finally {
            @unlink($errFile);
        }
    }

    /** .env: КЛЮЧ=значение, # — комментарий, кавычки вокруг значения снимаются. */
    public static function readEnv(?string $file): array
    {
        if ($file === null || !is_file($file)) {
            return [];
        }
        $env = [];
        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z_][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) {
                $env[$m[1]] = preg_replace('/^(["\'])(.*)\1$/', '$2', $m[2]);
            }
        }
        return $env;
    }
}
