#!/usr/bin/env bash
# Шаг вне кадра на стенде: bash off.sh ACTION=task LOGIN=v2_pm TITLE=мусора DECISION=Y
export PATH="/c/Program Files/Docker/Docker/resources/bin:$PATH:/usr/bin"; export MSYS_NO_PATHCONV=1
D="C:/OSPanel/home/_sandbox/2026-12-04-tasqaz-payments-video"
docker exec -i dev_php sh -c 'cat > /opt/www/upload/q_off.php' < "$D/offscreen.php"
args=(); for kv in "$@"; do args+=(-e "$kv"); done
docker exec "${args[@]}" dev_php php /opt/www/upload/q_off.php
