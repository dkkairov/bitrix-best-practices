<?php
// Архив тестовых карточек стенда перед записью: активные платежи и реестры → «Провал» без роботов и БП.
// MODE=archive — перевести и вывести JSON со старыми стадиями; MODE=restore FILE=… — вернуть стадии из JSON.
$_SERVER['DOCUMENT_ROOT'] = '/opt/www'; define('NOT_CHECK_PERMISSIONS', true);
require '/opt/www/bitrix/modules/main/include/prolog_before.php';
\Bitrix\Main\Loader::includeModule('crm');
$c = \Bitrix\Crm\Service\Container::getInstance();
$fail = [1040 => 'DT1040_9:FAIL', 1044 => 'DT1044_11:FAIL'];
$move = function (int $type, int $id, string $stage) use ($c) {
    $f = $c->getFactory($type); $it = $f->getItem($id); if (!$it) return 'нет элемента';
    $it->setStageId($stage);
    $r = $f->getUpdateOperation($it)->disableCheckAccess()->disableCheckFields()->disableAutomation()->disableBizProc()->launch();
    return $r->isSuccess() ? 'ok' : implode(';', $r->getErrorMessages());
};
if (getenv('MODE') === 'restore') {
    foreach (json_decode(file_get_contents(getenv('FILE')), true) as $row) echo $row['type'], ' ', $row['id'], ' ', $move($row['type'], $row['id'], $row['stage']), "\n";
    exit;
}
$out = [];
foreach ($fail as $type => $failStage) {
    $f = $c->getFactory($type);
    foreach ($f->getItems(['select' => ['ID', 'TITLE', 'STAGE_ID'], 'filter' => ['!@STAGE_ID' => [$failStage, str_replace('FAIL', 'SUCCESS', $failStage)]]]) as $it) {
        $out[] = ['type' => $type, 'id' => $it->getId(), 'title' => $it->getTitle(), 'stage' => $it->getStageId(), 'result' => $move($type, $it->getId(), $failStage)];
    }
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
