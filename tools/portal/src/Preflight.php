<?php
/**
 * Предупреждения перед первым apply по отчёту remote/preflight.php — то, что меняет смысл выкладки или
 * отключает её части. Чистый PHP, проверяется тестами без портала.
 */

declare(strict_types=1);

final class Preflight
{
    /** Роли, которые делают участника администратором и отключают роли спецификации. */
    public const ADMIN_ROLES = ['ADMIN', 'ADMIN_AUTOMATED_SOLUTION'];

    /** @return string[] */
    public static function warnings(array $spec, array $report): array
    {
        $out = [];
        if (($spec['sections'] ?? null) && !($report['license']['custom_sections'] ?? false)) {
            $out[] = 'цифровые рабочие места недоступны (лицензия или модуль intranet) — раздел sections не применится';
        }
        $base = $spec['currencies']['base'] ?? null;
        $have = $report['currency']['base'] ?? '';
        if ($base !== null && $have !== '' && $base !== $have) {
            $other = array_sum($report['currency']['deals_by_currency'] ?? []);
            $out[] = "базовая валюта портала {$have}, в спецификации {$base}: смена пересчитает суммы в учётной валюте"
                . ($other > 0 ? " (сделок: {$other})" : '') . ' — решить до apply';
        }
        foreach ($report['groups'] ?? [] as $code => $group) {
            $admin = array_filter($group['crm_roles'], fn (string $role) => in_array(strtok($role, ' '), self::ADMIN_ROLES, true));
            if ($admin) {
                $out[] = "у группы {$code} «{$group['name']}» роль-администратор: " . implode(', ', $admin)
                    . ' — роли спецификации для её участников не действуют';
            }
        }
        if (!($report['agents']['crontab_support'] ?? false)) {
            $out[] = 'агенты не на cron (BX_CRONTAB_SUPPORT): курсы d16.rates и напоминания БП пойдут только с хитами';
        }
        if (!empty($report['existing']['local']) && !($report['existing']['local_is_git'] ?? false)) {
            $out[] = '/local уже есть и это не git-клон: сверить содержимое до выкладки модулей ('
                . implode(', ', $report['existing']['local']) . ')';
        }
        return $out;
    }
}
