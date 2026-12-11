#!/bin/sh
set -eu
php /worker/runtime/firewall.php
exec setpriv --reuid=1000 --regid=1000 --clear-groups --bounding-set=-all --inh-caps=-all --ambient-caps=-all php /worker/runtime/worker.php
