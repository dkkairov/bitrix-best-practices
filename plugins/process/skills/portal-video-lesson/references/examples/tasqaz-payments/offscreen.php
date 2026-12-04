<?php
// Шаги вне кадра — ТОЛЬКО dev-стенд. От имени пользователей ролей, теми же путями, что и интерфейс:
// ответ на задание БП (PostTaskForm), реестр — сервис d16.registry, стадии — операции CRM с роботами.
//   ACTION=task LOGIN=… TITLE=<часть названия задания> DECISION=Y|N [COMMENT=…]
//   ACTION=registry LOGIN=<финдиректор> PAYMENT=<название платежа>   → реестр «Утверждение»
//   ACTION=pay LOGIN=<казначей> PAYMENT=<название> FILE=<путь в контейнере>  → «Оплачено»
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true); define('NOT_CHECK_PERMISSIONS', true);
require '/opt/www/bitrix/modules/main/include/prolog_before.php';
use Bitrix\Main\Loader;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
Loader::includeModule('crm'); Loader::includeModule('bizproc'); Loader::includeModule('d16.registry');

$login = getenv('LOGIN');
$user = CUser::GetByLogin($login)->Fetch() ?: exit("нет пользователя $login\n");
$uid = (int) $user['ID'];
global $USER; $USER->Authorize($uid);
$ctx = new Context(); $ctx->setUserId($uid);
$payments = Container::getInstance()->getFactory(1040);
$registries = Container::getInstance()->getFactory(1044);

function payment(string $title) {
    global $payments;
    $items = $payments->getItems(['filter' => ['=TITLE' => $title], 'order' => ['ID' => 'DESC'], 'limit' => 1]);
    return $items[0] ?? exit("нет платежа «{$title}»\n");
}

switch (getenv('ACTION')) {
    case 'task':
        $title = getenv('TITLE');
        $rs = CBPTaskService::GetList(['ID' => 'DESC'], ['USER_ID' => $uid, 'USER_STATUS' => CBPTaskUserStatus::Waiting], false, false,
            ['ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'NAME', 'DESCRIPTION', 'PARAMETERS', 'DOCUMENT_NAME', 'STATUS']);
        $task = null;
        while ($t = $rs->Fetch()) { if (mb_strpos($t['NAME'], $title) !== false) { $task = $t; break; } }
        if (!$task) { exit("нет задания «{$title}» у $login\n"); }
        if (is_string($task['PARAMETERS'])) { $task['PARAMETERS'] = unserialize($task['PARAMETERS'], ['allowed_classes' => false]); }
        $req = getenv('DECISION') === 'Y' ? ['approve' => 'Y'] : ['nonapprove' => 'Y'];
        $req['task_comment'] = (string) getenv('COMMENT');
        $errors = [];
        $ok = CBPDocument::PostTaskForm($task, $uid, $req, $errors, $user['NAME'] . ' ' . $user['LAST_NAME']);
        echo $ok ? "task {$task['ID']} answered\n" : 'errors: ' . json_encode($errors, JSON_UNESCAPED_UNICODE) . "\n";
        break;

    case 'registry':
        $p = payment(getenv('PAYMENT'));
        $reg = $registries->createItem(['TITLE' => 'Реестр платежей — Учебный объект, декабрь', 'ASSIGNED_BY_ID' => $uid]);
        $reg->set('UF_CRM_7_PROJECT', $p->get('UF_CRM_5_PROJECT'));
        $reg->set('UF_CRM_7_PLANNED_PAY_DATE', new \Bitrix\Main\Type\Date('10.12.2026', 'd.m.Y'));
        $r = $registries->getAddOperation($reg, $ctx)->launch();
        if (!$r->isSuccess()) { exit('add registry: ' . implode(';', $r->getErrorMessages()) . "\n"); }
        echo "registry {$reg->getId()}\n";
        $svc = \D16\Registry\Service\RegistryService::forUser(\D16\Registry\Settings::pairs()->byCode('payments'), $uid);
        echo 'add: ' . json_encode($svc->add($reg->getId(), [$p->getId()], false), JSON_UNESCAPED_UNICODE) . "\n";
        $reg = $registries->getItem($reg->getId());
        $reg->setStageId('DT1044_11:CONFIRMATION');
        $r = $registries->getUpdateOperation($reg, $ctx)->launch();
        echo $r->isSuccess() ? "registry → CONFIRMATION\n" : implode(';', $r->getErrorMessages()) . "\n";
        break;

    case 'pay':
        $p = payment(getenv('PAYMENT'));
        $GLOBALS['USER_FIELD_MANAGER']->Update('CRM_5', $p->getId(), ['UF_CRM_5_PAYMENT_ORDER' => CFile::MakeFileArray(getenv('FILE'))]);
        $p = $payments->getItem($p->getId());
        $p->set('UF_CRM_5_ACTUAL_PAY_DATE', new \Bitrix\Main\Type\Date());
        $p->setStageId('DT1040_9:PAID');
        $r = $payments->getUpdateOperation($p, $ctx)->launch();
        echo $r->isSuccess() ? "payment {$p->getId()} → PAID\n" : implode(';', $r->getErrorMessages()) . "\n";
        break;

    case 'stage':  // STAGE=APPROVAL|… — перевод с роботами, как из карточки
        $p = payment(getenv('PAYMENT'));
        $p->setStageId('DT1040_9:' . getenv('STAGE'));
        $r = $payments->getUpdateOperation($p, $ctx)->launch();
        echo $r->isSuccess() ? "payment {$p->getId()} → " . getenv('STAGE') . "\n" : implode(';', $r->getErrorMessages()) . "\n";
        break;

    default:
        exit("ACTION?\n");
}
