<?php

declare(strict_types=1);

/**
 * Элементы смарт-процесса из CSV (справочники): идемпотентно по ключу из полей.
 * Столбцы CSV — коды полей: TITLE и свои поля типа из спецификации. Повторный запуск не плодит дубли:
 * элемент с тем же ключом не создаётся; отличия существующих — замечание, обновление — только с --update
 * (иначе импорт затёр бы правки, сделанные на портале).
 */
final class Items
{
    /**
     * Типы своих полей, которые понимает импорт; crm — привязка к одному типу, в CSV название элемента;
     * date — ДД.ММ.ГГГГ или ГГГГ-ММ-ДД; money — «сумма|ВАЛЮТА». Множественное — только список: значения через «;».
     */
    public const TYPES = ['string', 'integer', 'double', 'boolean', 'date', 'money', 'enumeration', 'crm'];

    /** @return array<int, array<string, string>> строки CSV по заголовку; UTF-8, BOM допускается */
    public static function readCsv(string $file): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new PortalException("нет файла: {$file}");
        }
        $header = fgetcsv($handle, null, ',', '"', '');
        if (!$header) {
            throw new PortalException("{$file}: пустой файл");
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            if (count($cells) !== count($header)) {
                throw new PortalException("{$file}, строка {$line}: столбцов " . count($cells) . ', в заголовке ' . count($header));
            }
            $rows[] = array_combine($header, $cells);
        }
        fclose($handle);
        return $rows;
    }

    /**
     * Строки → канонические значения по типам полей спецификации.
     *
     * @param array $type смарт-процесс из Spec::normalize
     * @param string[] $key поля ключа
     * @return array<int, array<string, mixed>>
     */
    public static function normalize(array $rows, array $type, array $key, string $process): array
    {
        $errors = [];
        $columns = $rows ? array_keys($rows[0]) : [];
        foreach ($columns as $column) {
            if ($column !== 'TITLE' && !isset($type['fields'][$column])) {
                $errors[] = "столбец {$column}: нет такого поля у {$process} (допустимы TITLE и поля спецификации)";
            } elseif ($column !== 'TITLE' && !in_array($type['fields'][$column]['type'], self::TYPES, true)) {
                $errors[] = "столбец {$column}: тип {$type['fields'][$column]['type']} импорт не понимает; допустимы "
                    . implode(', ', self::TYPES);
            } elseif ($column !== 'TITLE' && $type['fields'][$column]['multiple'] && $type['fields'][$column]['type'] !== 'enumeration') {
                $errors[] = "столбец {$column}: множественное поле импорт понимает только у списка (enumeration)";
            } elseif ($column !== 'TITLE' && $type['fields'][$column]['type'] === 'crm' && count($type['fields'][$column]['link'] ?? []) !== 1) {
                $errors[] = "столбец {$column}: импорт понимает привязку к одному типу (link), а здесь "
                    . implode(', ', $type['fields'][$column]['link'] ?? []);
            }
        }
        foreach ($key as $column) {
            if (!in_array($column, $columns, true)) {
                $errors[] = "ключ {$column}: нет такого столбца";
            }
        }
        if ($errors) {
            throw new PortalException('импорт невозможен:', $errors);
        }
        $out = [];
        $seen = [];
        foreach ($rows as $n => $row) {
            $line = $n + 2;
            $item = [];
            foreach ($row as $column => $raw) {
                $raw = trim((string) $raw);
                $fieldType = $column === 'TITLE' ? 'string' : $type['fields'][$column]['type'];
                $where = "строка {$line}, {$column}";
                $item[$column] = match ($fieldType) {
                    'boolean' => self::flag($raw, $where, $errors),
                    'date' => self::date($raw, $where, $errors),
                    'money' => self::money($raw, $where, $errors),
                    'enumeration' => $type['fields'][$column]['multiple']
                        ? self::enumCodes($raw, $type['fields'][$column]['items'], $where, $errors)
                        : self::enumCode($raw, $type['fields'][$column]['items'], $where, $errors),
                    default => $raw,
                };
            }
            $id = self::keyOf($item, $key);
            if (isset($seen[$id])) {
                $errors[] = "строка {$line}: ключ повторяет строку {$seen[$id]} — " . implode(' / ', array_map(
                    fn ($c) => (string) $item[$c], $key));
            }
            $seen[$id] = $line;
            $out[] = $item;
        }
        if ($errors) {
            throw new PortalException('импорт невозможен:', $errors);
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $want из normalize
     * @param array<int, array<string, mixed>> $live с портала: id и те же столбцы (привязка — название элемента)
     * @param array<string, array{process: string, titles: array<string, string[]>}> $links поле-привязка → связанный
     *        тип и названия его элементов (в нижнем регистре → как на портале)
     * @return array{ops: array, errors: string[], notes: string[], same: int}
     */
    public static function plan(array $want, array $live, array $key, bool $update, array $links = []): array
    {
        $errors = [];
        $notes = [];
        // привязка — по названию: ровно один элемент связанного типа; значение — как на портале
        foreach ($want as $n => $item) {
            foreach ($links as $column => $link) {
                $title = (string) ($item[$column] ?? '');
                if ($title === '') {
                    continue;
                }
                $found = $link['titles'][mb_strtolower($title, 'UTF-8')] ?? [];
                if (count($found) === 1) {
                    $want[$n][$column] = $found[0];
                } else {
                    $errors[] = "строка " . ($n + 2) . ", {$column}: «{$title}» — " . ($found
                        ? "в {$link['process']} " . count($found) . ' элемента с таким названием'
                        : "нет в {$link['process']} (сначала импортируйте его элементы)");
                }
            }
        }
        $byKey = [];
        foreach ($live as $item) {
            $id = self::keyOf($item, $key);
            if (isset($byKey[$id])) {
                $errors[] = "на портале дубли по ключу: элементы {$byKey[$id]['id']} и {$item['id']}";
            }
            $byKey[$id] = $item;
        }
        $ops = [];
        $same = 0;
        $differ = 0;
        foreach ($want as $item) {
            $have = $byKey[self::keyOf($item, $key)] ?? null;
            if ($have === null) {
                $ops[] = ['op' => 'create', 'values' => $item];
                continue;
            }
            // множественный список — набор кодов: порядок на портале (SORT значений) не отличие
            $changed = array_filter($item, fn ($v, $c) => is_array($v)
                ? self::sorted($v) !== self::sorted((array) ($have[$c] ?? []))
                : ($have[$c] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
            if (!$changed) {
                $same++;
            } elseif ($update) {
                $ops[] = ['op' => 'update', 'id' => $have['id'], 'values' => $changed];
            } else {
                $differ++;
            }
        }
        if ($differ) {
            $notes[] = "элементов с отличиями от файла: {$differ} — не меняю (правки на портале важнее; --update перезапишет)";
        }
        $extra = count($live) - count($want) + count(array_filter($ops, fn ($o) => $o['op'] === 'create'));
        if ($extra > 0) {
            $notes[] = "элементов на портале не из файла: {$extra} (не удаляю)";
        }
        return ['ops' => $ops, 'errors' => $errors, 'notes' => $notes, 'same' => $same];
    }

    /** ДД.ММ.ГГГГ или ГГГГ-ММ-ДД → ГГГГ-ММ-ДД; пусто — пусто. */
    private static function date(string $raw, string $where, array &$errors): string
    {
        if ($raw === '') {
            return '';
        }
        foreach (['d.m.Y', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $raw);
            if ($date && $date->format($format) === $raw) {
                return $date->format('Y-m-d');
            }
        }
        $errors[] = "{$where}: дата — ДД.ММ.ГГГГ или ГГГГ-ММ-ДД, а здесь «{$raw}»";
        return '';
    }

    /**
     * «5 537 299 797,5|kzt» → «5537299797.50|KZT»: копейки округлены, валюта обязательна (без молчаливого умолчания).
     * Тот же вид отдаёт чтение с портала — сравнение строк.
     */
    public static function money(string $raw, string $where, array &$errors): string
    {
        if ($raw === '') {
            return '';
        }
        [$sum, $currency] = array_pad(explode('|', $raw, 2), 2, '');
        $currency = strtoupper(trim($currency));
        $sum = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($sum));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors[] = "{$where}: деньги — «сумма|ВАЛЮТА», а валюта не указана: «{$raw}»";
            return '';
        }
        if (!is_numeric($sum)) {
            $errors[] = "{$where}: деньги — сумма не число: «{$raw}»";
            return '';
        }
        return number_format(round((float) $sum, 2), 2, '.', '') . '|' . $currency;
    }

    /** @return string[] значения через «;» (код или подпись) → коды в порядке списка, без повторов */
    private static function enumCodes(string $raw, array $items, string $where, array &$errors): array
    {
        $codes = [];
        foreach (array_filter(array_map('trim', explode(';', $raw)), fn ($v) => $v !== '') as $value) {
            $codes[] = self::enumCode($value, $items, $where, $errors);
        }
        return array_values(array_filter(array_column($items, 'code'), fn ($c) => in_array($c, $codes, true)));
    }

    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    private static function keyOf(array $item, array $key): string
    {
        return json_encode(array_map(fn ($c) => mb_strtolower(trim((string) ($item[$c] ?? '')), 'UTF-8'), $key),
            JSON_UNESCAPED_UNICODE);
    }

    private static function flag(string $raw, string $where, array &$errors): bool
    {
        $value = mb_strtolower($raw, 'UTF-8');
        if (in_array($value, ['y', '1', 'true', 'да'], true)) {
            return true;
        }
        if (in_array($value, ['n', '0', 'false', 'нет', ''], true)) {
            return false;
        }
        $errors[] = "{$where}: да/нет — Y или N, а здесь «{$raw}»";
        return false;
    }

    private static function enumCode(string $raw, array $items, string $where, array &$errors): ?string
    {
        foreach ($items as $item) {
            if ($raw === $item['code'] || mb_strtolower($raw, 'UTF-8') === mb_strtolower($item['value'], 'UTF-8')) {
                return $item['code'];
            }
        }
        $errors[] = "{$where}: «{$raw}» — нет в списке (" . implode(', ', array_column($items, 'code')) . ')';
        return null;
    }
}
