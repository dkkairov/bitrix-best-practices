<?php
/**
 * Фрагменты спецификации — переиспользуемые куски шагов с параметрами, как функции.
 * Раскрываются до сборки: итоговый шаблон такой же, как если бы шаги были написаны копиями
 * (имена действий считаются от пути шага, а путь у раскрытого фрагмента тот же).
 *
 *   imports: [approval.fragments.yaml]      # библиотеки фрагментов, путь — от файла спецификации
 *   fragments:                              # свои фрагменты шаблона
 *     reminder:
 *       params: {users: кому, text: {default: Напоминание}}
 *       body: [{notify: {MessageUserTo: ["${users}"], MessageSite: "${text}"}}]
 *   steps:
 *     - use: reminder
 *       with: {users: "{=Variable:pm}"}
 *
 * Формат — tools/bpt/SPEC.md, раздел «Фрагменты».
 */

declare(strict_types=1);

final class Fragments
{
    /** Ссылка на параметр внутри тела фрагмента. */
    private const PARAM = '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/';
    private const WHOLE = '/^\$\{([A-Za-z_][A-Za-z0-9_]*)\}$/';
    private const DEFINITION_KEYS = ['description', 'params', 'body'];
    private const LIBRARY_KEYS = ['bizproc_fragments', 'fragments'];

    /** @param array<string, array{params: array, body: array, source: string}> $library */
    private function __construct(private readonly array $library)
    {
    }

    /**
     * Раскрыть фрагменты в шагах. $dir — папка файла спецификации, от неё считаются пути imports.
     * Возвращает спецификацию без imports и fragments; ошибки — BptException.
     */
    public static function expand(array $spec, ?string $dir = null): array
    {
        if (!array_key_exists('imports', $spec) && !array_key_exists('fragments', $spec)
            && !self::hasUse($spec['steps'] ?? [])) {
            return $spec;
        }
        $library = [];
        foreach (self::importList($spec['imports'] ?? []) as $i => $path) {
            $file = self::resolvePath($path, $dir, "imports[{$i}]");
            $data = SpecReader::read($file);
            $extra = array_diff(array_map('strval', array_keys($data)), self::LIBRARY_KEYS);
            $extra = array_filter($extra, static fn (string $key): bool => !str_starts_with($key, 'x-'));
            if ($extra) {
                throw new BptException("{$path}: в библиотеке фрагментов допустимы только ключи "
                    . implode(', ', self::LIBRARY_KEYS) . ' (и x-… для якорей YAML); лишние: ' . implode(', ', $extra));
            }
            $library = self::addFragments($library, $data['fragments'] ?? null, $path);
        }
        $library = self::addFragments($library, $spec['fragments'] ?? [], 'fragments');
        unset($spec['imports'], $spec['fragments']);
        if (array_key_exists('steps', $spec)) {
            $spec['steps'] = (new self($library))->walk($spec['steps'], 'steps', []);
        }
        return $spec;
    }

    /** Есть ли в дереве элемент списка {use: …}. */
    private static function hasUse(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (array_is_list($node)) {
            foreach ($node as $item) {
                if ((is_array($item) && !array_is_list($item) && array_key_exists('use', $item)) || self::hasUse($item)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($node as $value) {
            if (self::hasUse($value)) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] */
    private static function importList(mixed $imports): array
    {
        if (is_string($imports)) {
            return [$imports];
        }
        if (!is_array($imports) || !array_is_list($imports)
            || array_filter($imports, static fn ($p) => !is_string($p) || trim($p) === '')) {
            throw new BptException('imports: ожидается список путей к библиотекам фрагментов');
        }
        return $imports;
    }

    private static function resolvePath(string $path, ?string $dir, string $where): string
    {
        $absolute = (bool) preg_match('~^([A-Za-z]:)?[/\\\\]~', $path);
        if (!$absolute && $dir === null) {
            throw new BptException("{$where}: относительный путь «{$path}», а папка спецификации неизвестна"
                . ' — укажите абсолютный путь или собирайте из файла');
        }
        $full = $absolute ? $path : rtrim($dir, '/\\') . '/' . $path;
        if (!is_file($full)) {
            throw new BptException("{$where}: нет файла {$full}");
        }
        return $full;
    }

    /** Описания фрагментов из одного источника: проверка формы и повторов имён. */
    private static function addFragments(array $library, mixed $fragments, string $source): array
    {
        if ($fragments === null || $fragments === []) {
            return $library;
        }
        if (!is_array($fragments) || array_is_list($fragments)) {
            throw new BptException("{$source}: fragments — объект «имя → {description, params, body}»");
        }
        foreach ($fragments as $name => $def) {
            $name = (string) $name;
            $where = "{$source}: фрагмент «{$name}»";
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new BptException("{$where}: имя — латиница, цифры и подчёркивание");
            }
            if (isset($library[$name])) {
                throw new BptException("{$where}: имя уже занято фрагментом из {$library[$name]['source']}");
            }
            if (!is_array($def) || array_is_list($def)) {
                throw new BptException("{$where}: ожидается объект {description, params, body}");
            }
            $extra = array_diff(array_map('strval', array_keys($def)), self::DEFINITION_KEYS);
            if ($extra) {
                throw new BptException("{$where}: неизвестные ключи " . implode(', ', $extra)
                    . ' (допустимы ' . implode(', ', self::DEFINITION_KEYS) . ')');
            }
            if (!isset($def['body']) || !is_array($def['body']) || !array_is_list($def['body'])) {
                throw new BptException("{$where}: body — список шагов (или веток)");
            }
            $library[$name] = ['params' => self::params($def['params'] ?? [], $where), 'body' => $def['body'],
                'source' => $source];
        }
        return $library;
    }

    /**
     * Параметры: «имя: описание» или «имя: {description, default}». Без default — обязательный;
     * default: ~ — необязательный, ключ со значением "${имя}" тогда выпадает.
     *
     * @return array<string, array{required: bool, default: mixed}>
     */
    private static function params(mixed $params, string $where): array
    {
        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            throw new BptException("{$where}: params — объект «имя → описание»");
        }
        $out = [];
        foreach ($params as $name => $def) {
            $name = (string) $name;
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new BptException("{$where}: параметр «{$name}» — латиница, цифры и подчёркивание");
            }
            if (is_array($def) && !array_is_list($def)) {
                $extra = array_diff(array_map('strval', array_keys($def)), ['description', 'default']);
                if ($extra) {
                    throw new BptException("{$where}: у параметра «{$name}» неизвестные ключи " . implode(', ', $extra));
                }
                $out[$name] = ['required' => !array_key_exists('default', $def), 'default' => $def['default'] ?? null];
            } elseif ($def === null || is_string($def)) {
                $out[$name] = ['required' => true, 'default' => null];
            } else {
                throw new BptException("{$where}: параметр «{$name}» — описание строкой или {description, default}");
            }
        }
        return $out;
    }

    /** Обход дерева: элементы списков {use: …} заменяются раскрытым фрагментом. */
    private function walk(mixed $node, string $path, array $stack): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (!array_is_list($node)) {
            foreach ($node as $key => $value) {
                $node[$key] = $this->walk($value, "{$path}.{$key}", $stack);
            }
            return $node;
        }
        $out = [];
        foreach ($node as $i => $item) {
            if (is_array($item) && !array_is_list($item) && array_key_exists('use', $item)) {
                array_push($out, ...$this->call($item, "{$path}[{$i}]", $stack));
            } else {
                $out[] = $this->walk($item, "{$path}[{$i}]", $stack);
            }
        }
        return $out;
    }

    /** @return array раскрытые элементы (шаги или ветки) */
    private function call(array $item, string $path, array $stack): array
    {
        $extra = array_diff(array_map('strval', array_keys($item)), ['use', 'with']);
        if ($extra) {
            throw new BptException("{$path}: у вызова фрагмента только ключи use и with; лишние: " . implode(', ', $extra));
        }
        $name = $item['use'];
        if (!is_string($name) || !isset($this->library[$name])) {
            $known = $this->library ? implode(', ', array_keys($this->library)) : 'нет ни одного (fragments, imports)';
            throw new BptException("{$path}: неизвестный фрагмент «" . (is_string($name) ? $name : gettype($name))
                . "»; известные: {$known}");
        }
        if (in_array($name, $stack, true)) {
            throw new BptException("{$path}: фрагмент «{$name}» вызывает сам себя: " . implode(' → ', [...$stack, $name]));
        }
        $with = $item['with'] ?? [];
        if (!is_array($with) || ($with !== [] && array_is_list($with))) {
            throw new BptException("{$path}: with — объект «параметр → значение»");
        }
        $where = "{$path} ({$name})";
        $values = $this->bind($this->library[$name]['params'], $with, $where);
        $body = $this->substitute($this->library[$name]['body'], $values, $where);
        return $this->walk($body, "{$where}.body", [...$stack, $name]);
    }

    /** Значения параметров: переданные, затем умолчания (умолчание может ссылаться на параметры выше). */
    private function bind(array $params, array $with, string $where): array
    {
        $unknown = array_diff(array_map('strval', array_keys($with)), array_keys($params));
        if ($unknown) {
            throw new BptException("{$where}: неизвестные параметры " . implode(', ', $unknown)
                . '; у фрагмента есть: ' . ($params ? implode(', ', array_keys($params)) : 'никаких'));
        }
        $values = [];
        foreach ($params as $name => $def) {
            if (array_key_exists($name, $with)) {
                $values[$name] = $with[$name];
            } elseif ($def['required']) {
                throw new BptException("{$where}: не передан обязательный параметр «{$name}»");
            }
        }
        foreach ($params as $name => $def) {
            if (!array_key_exists($name, $values)) {
                $values[$name] = $this->substitute($def['default'], $values, "{$where}: умолчание «{$name}»");
            }
        }
        return $values;
    }

    /**
     * Подстановка ${имя}. Строка целиком "${имя}" заменяется значением любого типа; элемент списка
     * "${имя}" со значением-списком разворачивается в этот список; ключ со значением "${имя}" и
     * значением ~ выпадает. Внутри строки — только строка или число. Подставленное не пересматривается.
     */
    private function substitute(mixed $node, array $values, string $where): mixed
    {
        if (is_string($node)) {
            if (preg_match(self::WHOLE, $node, $m)) {
                return $this->value($m[1], $values, $where);
            }
            return preg_replace_callback(self::PARAM, function (array $m) use ($values, $where): string {
                $value = $this->value($m[1], $values, $where);
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    throw new BptException("{$where}: параметр «{$m[1]}» подставляется в строку, а его значение — "
                        . get_debug_type($value));
                }
                return (string) $value;
            }, $node);
        }
        if (!is_array($node)) {
            return $node;
        }
        if (array_is_list($node)) {
            $out = [];
            foreach ($node as $item) {
                $value = $this->substitute($item, $values, $where);
                if (is_string($item) && preg_match(self::WHOLE, $item) && is_array($value) && array_is_list($value)) {
                    array_push($out, ...$value);
                } else {
                    $out[] = $value;
                }
            }
            return $out;
        }
        $out = [];
        foreach ($node as $key => $item) {
            $value = $this->substitute($item, $values, $where);
            if ($value === null && is_string($item) && preg_match(self::WHOLE, $item)) {
                continue;
            }
            $newKey = is_string($key) ? $this->substitute($key, $values, $where) : $key;
            if (!is_string($newKey) && !is_int($newKey)) {
                throw new BptException("{$where}: ключ «{$key}» должен стать строкой, а стал " . get_debug_type($newKey));
            }
            $out[$newKey] = $value;
        }
        return $out;
    }

    private function value(string $name, array $values, string $where): mixed
    {
        if (!array_key_exists($name, $values)) {
            throw new BptException("{$where}: в теле фрагмента ссылка на " . '${' . $name . '}, такого параметра нет'
                . ($values ? '; параметры: ' . implode(', ', array_keys($values)) : ''));
        }
        return $values[$name];
    }
}
